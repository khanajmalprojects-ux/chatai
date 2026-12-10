<?php
declare(strict_types=1);

/**
 * Monetization helpers (Phase A). These only expose payment URLs that are
 * present in the environment AND are valid https URLs — so an unconfigured
 * deployment renders no donate/support UI anywhere. All rendering lives in the
 * shell/page templates; this module only returns values.
 */

if (!function_exists('monetize_stripe_url')) {
    /**
     * The environment value for $key, but only when it is a usable https URL.
     * This is the single honesty/safety gate: no http, no javascript:, no
     * empty string. Anything else returns '' so buttons stay hidden.
     */
    function monetize_stripe_url(string $key): string
    {
        require_once __DIR__ . '/env.php';
        $value = trim((string) env($key, ''));
        if ($value === '') {
            return '';
        }
        $parts = parse_url($value);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return '';
        }
        return $value;
    }
}

if (!function_exists('monetize_donate_url')) {
    function monetize_donate_url(): string
    {
        return monetize_stripe_url('CHATAIOPS_STRIPE_DONATE_URL');
    }
}

if (!function_exists('monetize_service_url')) {
    function monetize_service_url(): string
    {
        return monetize_stripe_url('CHATAIOPS_STRIPE_SERVICE_URL');
    }
}

if (!function_exists('monetize_has_offer')) {
    function monetize_has_offer(): bool
    {
        return monetize_donate_url() !== '' || monetize_service_url() !== '';
    }
}

if (!function_exists('monetize_upi_id')) {
    /**
     * A configured domestic UPI collect ID (name@bank), validated against a
     * conservative pattern. Returns '' unless a usable ID is set, so the UPI
     * donate UI stays hidden until the operator configures one.
     */
    function monetize_upi_id(): string
    {
        require_once __DIR__ . '/env.php';
        $id = trim((string) env('CHATAIOPS_UPI_ID', ''));
        if ($id === '' || !preg_match('/^[A-Za-z0-9._\-]{2,}@[A-Za-z0-9]{2,}$/', $id)) {
            return '';
        }
        return $id;
    }
}

if (!function_exists('monetize_upi_payee_name')) {
    function monetize_upi_payee_name(): string
    {
        require_once __DIR__ . '/env.php';
        $name = trim((string) env('CHATAIOPS_UPI_PAYEE_NAME', 'chataiopensource'));
        if ($name === '') {
            $name = 'chataiopensource';
        }
        return $name;
    }
}

if (!function_exists('monetize_upi_deep_link')) {
    /**
     * A upi://pay deep link that opens the payer's UPI app. Only meaningful in
     * India; foreign users use the Ko-fi / card links instead.
     */
    function monetize_upi_deep_link(): string
    {
        $id = monetize_upi_id();
        if ($id === '') {
            return '';
        }
        return 'upi://pay?pa=' . rawurlencode($id)
            . '&pn=' . rawurlencode(monetize_upi_payee_name())
            . '&cu=INR';
    }
}

if (!function_exists('monetize_alt_urls')) {
    /**
     * Optional secondary funding links (Ko-fi / GitHub Sponsors), filtered to
     * https URLs only.
     *
     * @return array<string,string> label => https url
     */
    function monetize_alt_urls(): array
    {
        $out = [];
        foreach ([
            'Ko-fi' => 'CHATAIOPS_KO_FI_URL',
            'GitHub Sponsors' => 'CHATAIOPS_GITHUB_SPONSORS_URL',
        ] as $label => $key) {
            $url = monetize_stripe_url($key);
            if ($url !== '') {
                $out[$label] = $url;
            }
        }
        return $out;
    }
}
