<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * An ERP / integration credential. The key is shown once at creation;
 * only its SHA-256 hash is stored. Format: qsl_<prefix>_<secret>.
 */
class ApiClient extends Model
{
    use BelongsToTenant, LogsActivity;

    /** Source of everything that comes from the Finax ERP. */
    public const FINAX = 'finax';

    public const SCOPES = [
        'master:read' => 'Kataloq oxumaq (müştəri, məhsul, anbar)',
        'master:write' => 'Kataloq yazmaq',
        'orders:read' => 'Sifarişləri oxumaq',
        'orders:write' => 'Sifariş yaratmaq / yeniləmək / ləğv etmək',
        'trips:read' => 'Reys və çatdırılma nəticələrini oxumaq',
        'stock:read' => 'Stok qalıqlarını oxumaq',
        'telemetry:write' => 'GPS mövqe və temperatur göndərmək',
        'stock:write' => 'Qəbul (ASN) göndərmək',
        'drivers:write' => 'Sürücüləri və işdə olmadıqları günləri göndərmək',
        'users:sync' => 'Finax istifadəçilərini sinxronlaşdırmaq',
    ];

    protected $guarded = ['id', 'key_hash', 'key_prefix'];

    protected $hidden = ['key_hash'];

    protected $attributes = ['is_active' => true, 'default_source' => 'erp'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'ip_allowlist' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /** Generates a new key, stores its hash and returns the plain key once. */
    public function issueKey(): string
    {
        $prefix = Str::lower(Str::random(10));
        $secret = Str::random(40);
        $this->key_prefix = $prefix;
        $this->key_hash = hash('sha256', $secret);

        return "qsl_{$prefix}_{$secret}";
    }

    public static function findByKey(string $plain): ?self
    {
        if (! preg_match('/^qsl_([a-z0-9]{10})_([A-Za-z0-9]{40})$/', $plain, $m)) {
            return null;
        }

        $client = static::query()->withoutGlobalScopes()->where('key_prefix', $m[1])->first();

        return $client && hash_equals($client->key_hash, hash('sha256', $m[2])) ? $client : null;
    }

    public function isUsable(?string $ip): bool
    {
        if (! $this->is_active || ($this->expires_at && $this->expires_at->endOfDay()->isPast())) {
            return false;
        }

        $allow = array_filter($this->ip_allowlist ?? []);

        return $allow === [] || ($ip !== null && IpUtils::checkIp($ip, $allow));
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['name', 'scopes', 'ip_allowlist', 'is_active', 'expires_at'])->logOnlyDirty();
    }
}
