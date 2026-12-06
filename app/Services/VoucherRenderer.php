<?php

namespace App\Services;

use App\Models\Voucher;

class VoucherRenderer
{
    public static function getPriceColor(float|int|string|null $price): string
    {
        $val = (int) round((float) ($price ?? 0));

        return match ($val) {
            1000 => '#FF1493',
            2000 => '#7CFC00',
            3000 => '#666666',
            5000 => '#FF4500',
            10000 => '#E65100',
            15000 => '#228B22',
            20000 => '#008000',
            30000 => '#FF00FF',
            50000 => '#E60C00',
            70000 => '#FF0000',
            default => '#BA68C8',
        };
    }

    public static function formatValidityLabel(?string $validity): string
    {
        if (! $validity) {
            return '';
        }

        $v = trim($validity);
        $last = strtolower(substr($v, -1));
        $num = substr($v, 0, -1);

        return match ($last) {
            'd' => "MASA AKTIF : {$num} HARI",
            'h' => "MASA AKTIF : {$num} Jam",
            'm' => "MASA AKTIF : {$num} Menit",
            'w' => 'MASA AKTIF : '.((int) $num * 7).' HARI',
            default => "MASA AKTIF : {$v}",
        };
    }

    public static function buildHotspotLoginUrl(string $dnsName, string $username, string $password): string
    {
        $cleanHost = rtrim((string) preg_replace('#^https?://#i', '', trim($dnsName) ?: 'hotspot.local'), '/');

        return 'http://'.$cleanHost.'/login?username='.rawurlencode($username).'&password='.rawurlencode($password);
    }

    /**
     * Render a voucher HTML template using exact Mikhmon QRious canvas & safe placeholder substitution.
     *
     * @param  array{hotspot_name?: string, dns_name?: string, currency?: string}  $branding
     */
    public static function render(
        string $templateHtml,
        Voucher $voucher,
        array $branding,
        ?string $logoUrl,
        bool $showQr,
        int $num,
    ): string {
        $currency = (string) ($branding['currency'] ?? 'Rp');
        $hotspotName = (string) ($branding['hotspot_name'] ?? 'HANS NETWORK');
        $dnsName = (string) ($branding['dns_name'] ?? 'hansnetwork.net');

        $priceFloat = (float) ($voucher->price ?? 0);
        $priceNumber = number_format($priceFloat, 0, ',', '.');
        $formattedPrice = $priceFloat > 0 ? "{$currency} {$priceNumber}" : '';

        $userMode = $voucher->user_mode ?: ($voucher->username === $voucher->password ? 'vc' : 'up');
        $loginUrl = self::buildHotspotLoginUrl($dnsName, $voucher->username, $voucher->password);

        $e = static fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

        $qrId = 'qr_'.$num;
        $qrHtml = '';
        if ($showQr) {
            // Render QR via escaped data attribute (initialized by static script in print.blade.php -> zero inline JS injection)
            $qrHtml = "<canvas class='qrcode' id='{$qrId}' data-qr-url='{$e($loginUrl)}'></canvas>";
        }

        // Defense-in-depth: sanitize template HTML before rendering
        $output = TemplateSanitizer::sanitizeHtml($templateHtml);
        $output = self::applyBlock($output, 'if_qr', $showQr);
        $output = self::applyBlock($output, 'if_vc', $userMode === 'vc');
        $output = self::applyBlock($output, 'if_up', $userMode === 'up');
        $output = self::applyBlock($output, 'if_logo', ! empty($logoUrl));
        $output = self::applyBlock($output, 'if_no_logo', empty($logoUrl));

        $replacements = [
            '{{username}}' => $e($voucher->username),
            '{{password}}' => $e($voucher->password ?: $voucher->username),
            '{{price}}' => $e($formattedPrice),
            '{{currency}}' => $e($currency),
            '{{price_number}}' => $e($priceNumber),
            '{{price_color}}' => self::getPriceColor($priceFloat),
            '{{validity}}' => $e($voucher->validity ?? ''),
            '{{validity_label}}' => $e(self::formatValidityLabel($voucher->validity)),
            '{{timelimit}}' => $e($voucher->time_limit ?? ''),
            '{{datalimit}}' => $e($voucher->data_limit ?? ''),
            '{{rate_limit}}' => $e($voucher->rate_limit ?? ''),
            '{{profile}}' => $e($voucher->profile ?? ''),
            '{{hotspot_name}}' => $e($hotspotName),
            '{{dns_name}}' => $e($dnsName),
            '{{logo}}' => $e($logoUrl ?? ''),
            '{{login_url}}' => $e($loginUrl),
            '{{num}}' => (string) $num,
            '{{date}}' => date('Y-m-d h:i:sa'),
            '{{comment}}' => $e($voucher->comment ?? ''),
            '{{qrcode}}' => $qrHtml,
        ];

        return strtr($output, $replacements);
    }

    private static function applyBlock(string $html, string $tag, bool $condition): string
    {
        return (string) preg_replace_callback(
            '/\{\{#' . preg_quote($tag, '/') . '\}\}([\s\S]*?)\{\{\/' . preg_quote($tag, '/') . '\}\}/',
            static fn (array $m): string => $condition ? $m[1] : '',
            $html
        );
    }
}
