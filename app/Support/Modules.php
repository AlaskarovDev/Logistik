<?php

namespace App\Support;

/**
 * Sellable product modules. A tenant's licence lists which of these are
 * enabled; "core" is always on.
 */
final class Modules
{
    public const CORE = 'core';
    public const RMS = 'rms';
    public const WMS = 'wms';
    public const FLEET = 'fleet';
    public const MOBILE = 'mobile';
    public const INTEGRATIONS = 'integrations';

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::CORE => __('Əsas (istifadəçilər, rollar, kataloq)'),
            self::RMS => __('RMS — marşrut və çatdırılma'),
            self::WMS => __('WMS — anbar idarəetməsi'),
            self::FLEET => __('Avtopark (Fleet)'),
            self::MOBILE => __('Mobil tətbiq (sürücü / anbardar)'),
            self::INTEGRATIONS => __('ERP inteqrasiyası (API, webhook, Excel)'),
        ];
    }

    /** @return list<string> */
    public static function sellable(): array
    {
        return array_values(array_diff(array_keys(self::labels()), [self::CORE]));
    }
}
