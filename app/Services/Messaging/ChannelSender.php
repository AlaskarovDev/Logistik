<?php

namespace App\Services\Messaging;

use App\Models\MessagingChannel;
use App\Support\Http\OutboundUrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Sends one message through one channel. */
class ChannelSender
{
    private const GRAPH = 'https://graph.facebook.com';

    /**
     * @param  array{event: string, params: array<string, string>}|null  $template  for channels that only accept approved templates
     * @return string|null the provider's message id
     *
     * @throws MessagingException
     */
    public function send(MessagingChannel $channel, string $phone, string $text, ?array $template = null): ?string
    {
        return match ($channel->driver) {
            'http' => $this->http($channel, $phone, $text),
            'whatsapp_cloud' => $this->whatsapp($channel, $phone, $text, $template),
            'test' => 'test-'.Str::random(8),
            default => throw new MessagingException("Naməlum kanal növü: {$channel->driver}"),
        };
    }

    /**
     * Any SMS gateway with an HTTP API. {to}, {text}, {login} and {secret} are
     * replaced in the URL and the body, escaped for the place they land in.
     */
    private function http(MessagingChannel $channel, string $phone, string $text): ?string
    {
        if ($channel->setting('ascii', true)) {
            $text = Str::ascii(strtr($text, ['ə' => 'e', 'Ə' => 'E', '—' => '-', '–' => '-']));
        }
        $values = ['{to}' => $phone, '{text}' => $text, '{login}' => (string) $channel->setting('login', ''), '{secret}' => (string) $channel->setting('secret', '')];
        $url = strtr((string) $channel->setting('url'), array_map('rawurlencode', $values));
        $format = $channel->setting('format', 'json');
        $request = $this->client($url)->withHeaders($this->headers($channel, $values));

        $response = $this->call($channel, function () use ($channel, $request, $url, $format, $values) {
            if ($channel->setting('method', 'POST') === 'GET') {
                return $request->get($url);
            }
            [$type, $escape] = match ($format) {
                'xml' => ['application/xml', fn (string $v) => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES)],
                'form' => ['application/x-www-form-urlencoded', 'rawurlencode'],
                default => ['application/json', fn (string $v) => substr(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 1, -1)],
            };

            return $request->withBody(strtr((string) $channel->setting('body'), array_map($escape, $values)), $type)->post($url);
        });

        $expected = (string) $channel->setting('success_contains', '');
        if ($expected !== '' && ! str_contains($response->body(), $expected)) {
            throw new MessagingException($this->clean($channel, __('Provayder mesajı qəbul etmədi: :b', ['b' => mb_substr($response->body(), 0, 200)])));
        }

        return null;
    }

    /** Business-initiated WhatsApp messages must use a template approved by Meta. */
    private function whatsapp(MessagingChannel $channel, string $phone, string $text, ?array $template): ?string
    {
        $name = $template ? $channel->setting('templates.'.$template['event']) : null;
        if ($template !== null && blank($name)) {
            throw new MessagingException(__('Bu hadisə üçün WhatsApp şablonu göstərilməyib.'));
        }
        $payload = $name
            ? ['type' => 'template', 'template' => [
                'name' => $name,
                'language' => ['code' => $channel->setting('language', 'az')],
                'components' => [['type' => 'body', 'parameters' => array_map(
                    fn (string $key) => ['type' => 'text', 'text' => filled($template['params'][$key] ?? null) ? $template['params'][$key] : '—'],
                    self::templateParams($channel),
                )]],
            ]]
            : ['type' => 'text', 'text' => ['body' => $text]];

        $url = self::GRAPH.'/'.$channel->setting('api_version', 'v26.0').'/'.rawurlencode((string) $channel->setting('phone_number_id')).'/messages';
        $response = $this->call($channel, fn () => $this->client($url)->withToken((string) $channel->setting('secret'))
            ->post($url, ['messaging_product' => 'whatsapp', 'to' => $phone, ...$payload]));

        return $response->json('messages.0.id');
    }

    /** @return list<string> placeholders in the order the approved template uses them */
    public static function templateParams(MessagingChannel $channel): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $channel->setting('params', 'company,orders,eta,link')))));
    }

    private function client(string $url): PendingRequest
    {
        return Http::timeout(config('integrations.webhook_timeout'))->withoutRedirecting()
            ->withOptions(OutboundUrlGuard::pinnedOptions($url));
    }

    private function call(MessagingChannel $channel, callable $send): Response
    {
        try {
            $response = $send();
        } catch (ConnectionException $e) {
            throw new MessagingException($this->clean($channel, $e->getMessage()));
        }
        if (! $response->successful()) {
            throw new MessagingException($this->clean($channel, 'HTTP '.$response->status().': '.($response->json('error.message') ?? mb_substr($response->body(), 0, 200))));
        }

        return $response;
    }

    /** @return array<string, string> */
    private function headers(MessagingChannel $channel, array $values): array
    {
        // Line breaks would let a value inject further headers.
        $values = array_map(fn (string $v) => str_replace(["\r", "\n"], ' ', $v), $values);

        return array_map(fn ($v) => strtr((string) $v, $values), array_filter((array) $channel->setting('headers', []), 'filled'));
    }

    /** Errors are shown in the panel: never let a credential through (URLs may carry it). */
    private function clean(MessagingChannel $channel, string $error): string
    {
        foreach (['secret', 'login'] as $key) {
            $value = (string) $channel->setting($key, '');
            if ($value !== '') {
                $error = str_replace([$value, rawurlencode($value)], '***', $error);
            }
        }

        // Keys typed straight into the URL.
        $error = preg_replace('~(https?://[^\s?]+)\?\S*~', '$1?***', $error);

        return mb_substr($error, 0, 500);
    }
}
