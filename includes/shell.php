<?php
/**
 * Shared page chrome for the chataiopensource.com UI.
 *
 * Every public page renders the same sidebar, mobile header, search dialog and
 * toast region. Keeping them here means a layout fix only has to happen once.
 */

// env.php is safe to load early: it only parses .env, it never opens a
// database. shell.php needs it because arena_head() reads CHATAIOPS_SITE_URL
// for the canonical URL on EVERY page, and the ad tag's own require_once only
// ran on the pages that opt into ads.
require_once __DIR__ . '/env.php';

// Strip X-Powered-By to avoid leaking server version info.
header_remove('X-Powered-By');

if (!function_exists('arena_escape')) {
    function arena_escape($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!defined('ASSET_VERSION')) {
    // Bump when CSS/JS assets change so browsers drop cached copies. A single
    // constant keeps every asset on the same release stamp instead of a handful
    // of hand-edited ?v=N markers.
    define('ASSET_VERSION', '7');
}

if (!function_exists('arena_asset')) {
    /**
     * Return a cache-busted URL for a static asset.
     *
     * The version stamp is the first 8 hex chars of the file's SHA-256, so
     * browsers can cache assets for a year (immutable) and the stamp changes
     * automatically when the file content changes - no manual version bump
     * required. Falls back to ASSET_VERSION if the file is missing (e.g. a
     * CDN-hosted asset or a path that doesn't resolve on disk).
     */
    function arena_asset(string $path): string
    {
        $base = preg_replace('/\?v=[^&]*/', '', $path) ?? $path;
        $fingerprint = asset_fingerprint($base);
        if ($fingerprint !== null) {
            return $base . '?v=' . $fingerprint;
        }
        return $base . '?v=' . ASSET_VERSION;
    }
}

if (!function_exists('asset_fingerprint')) {
    /**
     * Compute the first 8 hex chars of a file's SHA-256, or null when the file
     * cannot be read (e.g. it lives on a CDN or doesn't exist on disk).
     */
    function asset_fingerprint(string $path): ?string
    {
        $resolved = realpath($path);
        if ($resolved === false || !is_file($resolved)) {
            return null;
        }
        $hash = hash_file('sha256', $resolved);
        return $hash === false ? null : substr($hash, 0, 8);
    }
}

if (!defined('CSP_NONCE')) {
    // Per-request nonce for the owned inline <script> blocks (theme toggle, ad
    // deferral, support-page handlers). Minted once so the CSP header and every
    // nonce attribute agree; the header must come from PHP because Apache cannot
    // know this random value.
    define('CSP_NONCE', base64_encode(random_bytes(16)));
}

if (!function_exists('csp_nonce')) {
    function csp_nonce(): string
    {
        return CSP_NONCE;
    }
}

if (!function_exists('csp_header')) {
    /**
     * Emit the Content-Security-Policy header. Sent only from arena_head(),
     * which is the single place the nonce is known; adding a second, static CSP
     * in .htaccess/router.php would intersect with this one (browsers enforce
     * the strictest combination) and is deliberately avoided.
     */
    function csp_header(): void
    {
        if (headers_sent()) {
            return;
        }
        $n = CSP_NONCE;
        $policy = "default-src 'self'; "
            . "script-src 'self' 'nonce-$n' 'unsafe-inline' https://5gvci.com https://checkout.razorpay.com; "
            . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://fonts.gstatic.com; "
            . "font-src 'self' https://fonts.gstatic.com; "
            . "img-src 'self' data: blob: https:; "
            . "connect-src 'self' https: wss:; "
            . "media-src 'self' blob: https:; "
            . "frame-src https://checkout.razorpay.com https://5gvci.com; "
            . "frame-ancestors 'none'; "
            . "object-src 'none'; "
            . "base-uri 'self'; "
            . "form-action 'self' https://checkout.razorpay.com";
        header('Content-Security-Policy: ' . $policy);
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('X-XSS-Protection: 0');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
    }
}

if (!function_exists('agent_accepts_markdown')) {
    /** True when the client explicitly asks for a Markdown representation. */
    function agent_accepts_markdown(): bool
    {
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        return str_contains($accept, 'text/markdown') || str_contains($accept, 'text/x-markdown');
    }
}

if (!function_exists('arena_send_markdown')) {
    /** Serve a Markdown representation and stop (for agent-friendly responses). */
    function arena_send_markdown(string $markdown): void
    {
        if (!headers_sent()) {
            header('Content-Type: text/markdown; charset=utf-8');
            header('Vary: Accept');
            header('Link: </llms.txt>; rel="describedby"; type="text/plain"');
        }
        echo $markdown;
        exit;
    }
}

if (!function_exists('arena_ad_tag')) {
    /**
     * The site-wide third-party ad tag.
     *
     * Deliberately opt-in and deliberately NOT on any page that runs a model
     * response. That is not a style preference, it is the product's core
     * invariant: in blind Battle mode the model identity must not reach the
     * client until after the vote. A script in <head> can hook fetch and
     * XMLHttpRequest, so on a battle page it could read the response text that
     * we spent a whole hardening pass keeping model-identifying, and it could
     * rewrite the rendered columns right before somebody votes. Corrupted vote
     * data is a worse outcome for this app than no revenue at all.
     *
     * So the tag ships only on the read-only marketing and reference pages,
     * and every call site has to ask for it by name. A new page defaults to no
     * third-party JavaScript, which is the direction that fails safely.
     */
    function arena_ad_tag(): string
    {
        $zone = env('CHATAIOPS_AD_ZONE', '11916272');
        if ($zone === '' || $zone === '0') {
            return '';
        }
        // The zone is a hex-ish id from the ad network's dashboard. Refuse
        // anything that could break out of the attribute rather than trusting
        // a config value to be well formed.
        if (preg_match('/[^A-Za-z0-9_-]/', $zone) === 1) {
            return '';
        }
        // The exact tag supplied for this deployment, with the zone substituted:
        //   <script src="https://5gvci.com/act/files/tag.min.js?z=11916272"
        //           data-cfasync="false" async></script>
        //
        // This previously emitted a different URL shape entirely
        // (https://5gvci.com/{zone}/invoke.js), which is not the tag that was
        // provided. A test asserting the ad domain was passing against a string
        // that appears nowhere in the codebase, so nothing caught it. Both the
        // script and the `async`/`data-cfasync` attributes are kept exactly as
        // given: `data-cfasync="false"` asks Cloudflare not to reorder the tag
        // against the loader, and dropping it changes how the loader is fetched.
        return sprintf(
            '    <script src="https://5gvci.com/act/files/tag.min.js?z=%s" data-cfasync="false" async></script>' . "\n",
            arena_escape($zone)
        );
    }
}

if (!function_exists('arena_ad_deferred')) {
    /**
     * Emit the third-party ad tag deferred behind the consent gate.
     *
     * The raw tag string is placed inside an inert <template>, so the page
     * still contains it verbatim (the suite pins its presence and the ads
     * the owner chose) but nothing is fetched or run until the visitor
     * consents. A tiny guard injects the template's scripts when consent is
     * already stored as "accept", and exposes window.__arenaAdsInject for the
     * consent dialog's Accept button (assets/app.js) to call on accept.
     *
     * Only the 5gvci tag is deferred here, and only on pages that opt in
     * ($ads). Any third-party script in <head> can hook fetch/XHR and read
     * model response text, breaking blind Battle integrity — so no ad tag is
     * loaded on battle or admin pages.
     */
    function arena_ad_deferred(bool $ads): string
    {
        $gvci = $ads ? arena_ad_tag() : '';
        if ($gvci === '') {
            return '';
        }
        return '<template id="ad-templates">' . "\n"
            . $gvci
            . '</template>' . "\n"
            . '<script nonce="' . csp_nonce() . '">'
            . '(function(){'
            . 'var c=null;try{c=localStorage.getItem("arena-consent");}catch(e){}'
            . 'var injected=false;'
            . 'function inject(){'
            . 'if(injected)return;var t=document.getElementById("ad-templates"),h=document.head;'
            . 'if(!t||!h)return;injected=true;'
            . 'Array.prototype.slice.call(t.content.querySelectorAll("script")).forEach(function(s){'
            . 'var n=document.createElement("script");'
            . 'for(var i=0;i<s.attributes.length;i++){var a=s.attributes[i];n.setAttribute(a.name,a.value);}'
            . 'if(s.src){n.src=s.src;}else{n.textContent=s.textContent;}'
            . 'h.appendChild(n);'
            . '});'
            . '}'
            . 'if(c==="accept"){inject();}'
            . 'window.__arenaAdsInject=inject;'
            . '})();'
            . '</script>' . "\n";
    }
}

if (!function_exists('arena_head')) {
    /**
     * @param string      $title
     * @param string      $description
     * @param string      $bodyClass
     * @param string[]    $scripts Page scripts loaded after assets/app.js.
     * @param string      $page Stable page key used by history restoration.
     * @param string      $arena Arena slug (see includes/arena.php). Emitted as
     *                           data-arena so the client can send it with the
     *                           battle request and render arena-specific UI
     *                           without a second round-trip.
     * @param bool        $ads Opt in to third-party ads. See
     *                           arena_ad_deferred(): never set this on a page that
     *                           renders a model response.
     */
    function arena_head(string $title, string $description, string $bodyClass = 'page-battle', array $scripts = ['assets/app.js'], string $page = 'battle', string $arena = '', bool $ads = false, ?string $ogImage = null, ?string $canonicalOverride = null): void
    {
        csp_header();

        // Content negotiation: serve a Markdown representation when an agent
        // explicitly requests it (Accept: text/markdown). This cuts token cost
        // dramatically versus HTML for agent consumers.
        if (agent_accepts_markdown()) {
            $mdPath = __DIR__ . '/../llms.txt';
            if (is_file($mdPath)) {
                arena_send_markdown(file_get_contents($mdPath));
            }
        }
        $extra = '';
        foreach ($scripts as $script) {
            if ($script === 'assets/app.js') {
                continue;
            }
            $extra .= sprintf('<script src="%s" defer></script>' . "\n    ", arena_escape(arena_asset($script)));
        }
        // Global modules. A page's own $scripts array REPLACES the default, so
        // anything that must exist on every page is injected here,
        // unconditionally, rather than being added to the default list where a
        // page-level override would drop it.
        $extra .= '    <script src="' . arena_escape(arena_asset('assets/notify.js')) . '" defer></script>' . "\n    ";
        $extra .= '    <script src="' . arena_escape(arena_asset('assets/rewards.js')) . '" defer></script>' . "\n    ";
        $extra .= '    <script src="' . arena_escape(arena_asset('assets/agent-ready.js')) . '" defer></script>' . "\n    ";
        // Shared battles are one person's conversation. Keep them out of
        // search indexes at the source, not via JS after the fact.
        $robots = $page === 'battle-share' ? '    <meta name="robots" content="noindex, nofollow">' . "\n" : '';
        // Third-party ads load only after the visitor consents (see
        // arena_ad_deferred()). The exact tags stay in the markup so the suite
        // can pin their presence, but they remain inert until injection.
        $deferredAds = arena_ad_deferred($ads);

        // Canonical URL: the site root plus the normalized request path. A
        // trailing slash is stripped (except on the root) so a page has one
        // canonical address regardless of how it was linked. Share pages are
        // noindexed and their queries are ignored, so they canonicalize to the
        // bare battle route. $canonicalOverride lets a page that owns a stable
        // address (e.g. a model page keyed by slug) pin its own canonical
        // instead of inheriting whatever query string the visitor used.
        $reqPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $reqPath = urldecode(is_string($reqPath) ? $reqPath : '/');
        if ($reqPath !== '/' && str_ends_with($reqPath, '/')) {
            $reqPath = rtrim($reqPath, '/');
        }
        $siteRoot = rtrim((string) env('CHATAIOPS_SITE_URL', 'https://chataiopensource.com'), '/');
        $canonical = $canonicalOverride ?? $siteRoot . ($reqPath === '' ? '/' : $reqPath);
        // One escaped copy each: the same strings feed <title>, the meta
        // description, and the Open Graph / Twitter tags below.
        $escTitle = arena_escape($title);
        $escDescription = arena_escape($description);

        // RFC 8288 Link headers: point agents at the site summary and, on the
        // homepage, at the Markdown representation served for Accept: text/markdown.
        $linkParts = ['<' . $siteRoot . '/llms.txt>; rel="describedby"; type="text/plain"'];
        if ($reqPath === '/' || $reqPath === '/index.php') {
            $linkParts[] = '<' . $siteRoot . '/index.php>; rel="alternate"; type="text/markdown"';
        }
        if (!headers_sent()) {
            header('Link: ' . implode(', ', $linkParts));
        }

        // One @graph covers the business, the site and the web app so agents
        // get a complete, linked entity description on every page.
        $orgId = $siteRoot . '/#organization';
        $siteId = $siteRoot . '/#website';
        $appId = $siteRoot . '/#webapp';
        $structuredLd = [
            '@context' => 'https://schema.org',
            '@graph' => [
                [
                    '@type' => 'Organization',
                    '@id' => $orgId,
                    'name' => 'chataiopensource.com',
                    'url' => $siteRoot . '/',
                    'logo' => $siteRoot . '/assets/favicon.svg',
                    'description' => 'A self-hosted, open-source platform for comparing AI models through blind, anonymous battles.',
                    'sameAs' => [
                        'https://github.com/sponsors/me',
                        $siteRoot . '/funding.php',
                    ],
                    'contactPoint' => [
                        [
                            '@type' => 'ContactPoint',
                            'contactType' => 'customer support',
                            'email' => 'contact@chataiopensource.com',
                            'url' => $siteRoot . '/contact.php',
                        ],
                    ],
                ],
                [
                    '@type' => 'WebSite',
                    '@id' => $siteId,
                    'name' => 'chataiopensource.com',
                    'url' => $siteRoot . '/',
                    'publisher' => ['@id' => $orgId],
                    'potentialAction' => [
                        '@type' => 'SearchAction',
                        'target' => [
                            '@type' => 'EntryPoint',
                            'urlTemplate' => $siteRoot . '/search.php?q={search_string}',
                        ],
                        'query-input' => 'required name=search_string',
                    ],
                ],
                [
                    '@type' => 'WebApplication',
                    '@id' => $appId,
                    'name' => 'chataiopensource',
                    'url' => $siteRoot . '/',
                    'applicationCategory' => 'DeveloperApplication',
                    'operatingSystem' => 'Any web browser',
                    'description' => 'Blind side-by-side comparison of AI models with community Elo ratings and leaderboards.',
                    'isAccessibleForFree' => true,
                    'offers' => [
                        '@type' => 'Offer',
                        'price' => '0',
                        'priceCurrency' => 'USD',
                    ],
                    'publisher' => ['@id' => $orgId],
                ],
            ],
        ];
        $structuredOrg = ['@context' => 'https://schema.org'] + $structuredLd['@graph'][0];
        $structuredSite = [
            '@context' => 'https://schema.org',
            '@graph' => [$structuredLd['@graph'][1], $structuredLd['@graph'][2]],
        ];
        $structuredOrgJson = json_encode($structuredOrg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        $structuredSiteJson = json_encode($structuredSite, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= $escTitle ?></title>
    <meta name="description" content="<?= $escDescription ?>">
    <link rel="canonical" href="<?= arena_escape($canonical) ?>">
    <?= $robots ?>    <meta name="theme-color" media="(prefers-color-scheme: light)" content="#f7f7f5">
    <meta name="theme-color" media="(prefers-color-scheme: dark)" content="#11110f">
    <meta name="color-scheme" content="light dark">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500&display=swap">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="chataiopensource.com">
    <meta property="og:title" content="<?= $escTitle ?>">
    <meta property="og:description" content="<?= $escDescription ?>">
    <meta property="og:url" content="<?= arena_escape($canonical) ?>">
    <?php if ($ogImage !== null): ?>
    <meta property="og:image" content="<?= arena_escape($ogImage) ?>">
    <?php endif; ?>
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="<?= $escTitle ?>">
    <meta name="twitter:description" content="<?= $escDescription ?>">
    <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
    <link rel="manifest" href="manifest.webmanifest">
    <!-- Structured data: Organization, WebSite, WebApplication -->
    <script type="application/ld+json" nonce="<?= csp_nonce() ?>"><?= $structuredOrgJson ?></script>
    <script type="application/ld+json" nonce="<?= csp_nonce() ?>"><?= $structuredSiteJson ?></script>
    <script nonce="<?= csp_nonce() ?>">
        (() => {
            try {
                const saved = localStorage.getItem('arena-theme') || 'system';
                const dark = saved === 'dark' || (saved === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
                document.documentElement.dataset.theme = dark ? 'dark' : 'light';
            } catch (_) {
                document.documentElement.dataset.theme = 'light';
            }
        })();
    </script>
    <link rel="stylesheet" href="<?= arena_escape(arena_asset('assets/style.css')) ?>">
    <link rel="stylesheet" href="<?= arena_escape(arena_asset('assets/polish.css')) ?>">
    <link rel="stylesheet" href="<?= arena_escape(arena_asset('assets/responsive.css')) ?>">
    <link rel="stylesheet" href="<?= arena_escape(arena_asset('assets/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= arena_escape(arena_asset('assets/base.css')) ?>">
    <link rel="stylesheet" href="<?= arena_escape(arena_asset('assets/lumen-apply.css')) ?>">
    <link rel="stylesheet" href="<?= arena_escape(arena_asset('assets/chatfx.css')) ?>">
    <script src="<?= arena_escape(arena_asset('assets/app.js')) ?>" defer></script>
    <?= $extra ?><?= $deferredAds ?>
</head>
<body class="<?= arena_escape($bodyClass) ?>" data-page="<?= arena_escape($page) ?>"<?= $arena !== '' ? ' data-arena="' . arena_escape($arena) . '"' : '' ?>>
    <a class="skip-link" href="#main-content">Skip to main content</a>

    <div class="aurora" aria-hidden="true"><i class="aurora-orb"></i><i class="aurora-orb"></i><i class="aurora-orb"></i></div>

    <div class="app-shell">
<?php
    }
}

if (!function_exists('arena_sidebar')) {
    /**
     * @param string $active One of: battle, code, webdev, vision, search, image, video,
     *                       compare, direct, leaderboard, models, model,
     *                       how, faq, blog, datasets, about, support, privacy, terms, admin
     */
    function arena_sidebar(string $active = 'battle'): void
    {
        $links = [
            'agent' => ['href' => 'agent.php', 'icon' => 'code', 'label' => 'Agent'],
            'battle' => ['href' => 'index.php', 'icon' => 'swords', 'label' => 'Battle'],
            'direct' => ['href' => 'direct.php', 'icon' => 'chat', 'label' => 'Chat'],
        ];
        ?>
        <aside class="sidebar" id="app-sidebar" aria-label="Primary navigation">
            <div class="sidebar-header">
                <a class="brand" href="index.php" aria-label="chataiopensource.com home">
                    <span class="brand-mark" aria-hidden="true">
                        <svg viewBox="0 0 24 24"><path d="M5 17.5 9.5 13 5 8.5M12.5 15.5h6.5"/></svg>
                    </span>
                    <span class="brand-name">chataiopensource<span class="brand-dot" aria-hidden="true">.</span></span>
                    <span class="brand-badge">com</span>
                </a>
                <button class="icon-button sidebar-close" type="button" data-sidebar-close aria-label="Close navigation">
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-x"></use></svg>
                </button>
                <button class="icon-button sidebar-collapse-toggle" type="button" data-sidebar-collapse aria-label="Collapse sidebar">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M15 6l-6 6 6 6"/></svg>
                </button>
            </div>

            <div class="sidebar-scroll">
                <div class="sidebar-primary">
                    <a class="sidebar-link sidebar-new-link" href="index.php">
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-edit"></use></svg>
                        <span>New battle</span>
                        <span class="sidebar-shortcut" aria-hidden="true">N</span>
                    </a>
                    <nav class="sidebar-nav" aria-label="Main pages">
                        <?php foreach ($links as $key => $link):
                            $isActive = $key === $active; ?>
                            <a class="sidebar-link<?= $isActive ? ' is-active' : '' ?>" href="<?= arena_escape($link['href']) ?>"<?= $isActive ? ' aria-current="page"' : '' ?>>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-<?= arena_escape($link['icon']) ?>"></use></svg>
                                <span><?= arena_escape($link['label']) ?></span>
                            </a>
                        <?php endforeach; ?>
                        <button class="sidebar-link" id="open-history-search" type="button">
                            <svg aria-hidden="true"><use href="assets/icons.svg#icon-search"></use></svg>
                            <span>Search history</span>
                            <span class="sidebar-shortcut" aria-hidden="true">⌘K</span>
                        </button>
                    </nav>
                </div>

                <section class="sidebar-group" aria-labelledby="group-tools-title">
                    <div class="sidebar-section-label"><span id="group-tools-title">Tools</span></div>
                    <a class="sidebar-link<?= $active === 'sandbox' ? ' is-active' : '' ?>" href="sandbox.php"<?= $active === 'sandbox' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-bug"></use></svg>
                        <span>Sandbox</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'workspace' ? ' is-active' : '' ?>" href="workspace.php"<?= $active === 'workspace' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-columns"></use></svg>
                        <span>Workspace</span>
                    </a>
                </section>

                <section class="sidebar-group" aria-labelledby="group-arenas-title">
                    <div class="sidebar-section-label"><span id="group-arenas-title">Arenas</span></div>
                    <a class="sidebar-link<?= $active === 'code' ? ' is-active' : '' ?>" href="code.php"<?= $active === 'code' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-code"></use></svg>
                        <span>Code</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'webdev' ? ' is-active' : '' ?>" href="webdev.php"<?= $active === 'webdev' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-columns"></use></svg>
                        <span>WebDev</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'copilot' ? ' is-active' : '' ?>" href="copilot.php"<?= $active === 'copilot' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-sparkles"></use></svg>
                        <span>Copilot</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'vision' ? ' is-active' : '' ?>" href="vision.php"<?= $active === 'vision' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-search"></use></svg>
                        <span>Vision</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'search' ? ' is-active' : '' ?>" href="search-arena.php"<?= $active === 'search' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-filter"></use></svg>
                        <span>Search</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'document' ? ' is-active' : '' ?>" href="document.php"<?= $active === 'document' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-book"></use></svg>
                        <span>Document</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'image' ? ' is-active' : '' ?>" href="image.php"<?= $active === 'image' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-pen"></use></svg>
                        <span>Image</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'image-edit' ? ' is-active' : '' ?>" href="image-edit.php"<?= $active === 'image-edit' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-sliders"></use></svg>
                        <span>Image Edit</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'audio' ? ' is-active' : '' ?>" href="audio.php"<?= $active === 'audio' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-music"></use></svg>
                        <span>Audio</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'video' ? ' is-active' : '' ?>" href="video.php"<?= $active === 'video' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-clock"></use></svg>
                        <span>Video</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'agents' ? ' is-active' : '' ?>" href="agents.php"<?= $active === 'agents' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-users"></use></svg>
                        <span>Agent Battle</span>
                    </a>
                    <a class="sidebar-link<?= $active === 'models' ? ' is-active' : '' ?>" href="explorer.php"<?= $active === 'models' ? ' aria-current="page"' : '' ?>>
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-chart"></use></svg>
                        <span>Explorer</span>
                    </a>
                </section>

                <section class="history-section" aria-labelledby="history-title">
                    <div class="sidebar-section-label">
                        <span id="history-title">Recent</span>
                        <button class="text-button" id="clear-history" type="button">Clear</button>
                    </div>
                    <div class="battle-history" id="battle-history">
                        <p class="history-empty">Your battles will appear here.</p>
                    </div>
                </section>
            </div>

            <div class="sidebar-footer">
                <a class="sidebar-link<?= $active === 'how' ? ' is-active' : '' ?>" href="how-it-works.php"<?= $active === 'how' ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-info"></use></svg>
                    <span>How it works</span>
                </a>
                <a class="sidebar-link<?= $active === 'faq' ? ' is-active' : '' ?>" href="faq.php"<?= $active === 'faq' ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-info"></use></svg>
                    <span>FAQ</span>
                </a>
                <a class="sidebar-link<?= $active === 'blog' ? ' is-active' : '' ?>" href="blog.php"<?= $active === 'blog' ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-book"></use></svg>
                    <span>Blog</span>
                </a>
                <a class="sidebar-link<?= $active === 'datasets' ? ' is-active' : '' ?>" href="datasets.php"<?= $active === 'datasets' ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-chart"></use></svg>
                    <span>Datasets</span>
                </a>
                <a class="sidebar-link<?= $active === 'about' ? ' is-active' : '' ?>" href="about.php"<?= $active === 'about' ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-sparkles"></use></svg>
                    <span>About</span>
                </a>
                <a class="sidebar-link<?= $active === 'support' ? ' is-active' : '' ?>" href="support.php"<?= $active === 'support' ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-message"></use></svg>
                    <span>Support</span>
                </a>
                <a class="sidebar-link<?= $active === 'privacy' ? ' is-active' : '' ?>" href="privacy.php"<?= $active === 'privacy' ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-shield"></use></svg>
                    <span>Privacy</span>
                </a>
                <a class="sidebar-link<?= $active === 'terms' ? ' is-active' : '' ?>" href="terms.php"<?= $active === 'terms' ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-book"></use></svg>
                    <span>Terms</span>
                </a>
                <a class="sidebar-link<?= $active === 'contact' ? ' is-active' : '' ?>" href="contact.php"<?= $active === 'contact' ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-message"></use></svg>
                    <span>Contact</span>
                </a>
                <button class="sidebar-link notify-toggle" id="notify-toggle" type="button" aria-label="Enable notifications">
                    <svg class="notify-bell" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 3a6 6 0 0 0-6 6c0 3.5-1.5 5.5-2.5 6.5h17c-1-1-2.5-3-2.5-6.5a6 6 0 0 0-6-6Zm-2.5 14a2.5 2.5 0 0 0 5 0"/></svg>
                    <span class="notify-label">Enable notifications</span>
                    <span class="notify-dot" hidden aria-hidden="true"></span>
                </button>
                <?php
                require_once __DIR__ . '/monetize.php';
                if (monetize_donate_url() !== ''): ?>
                <a class="button button-primary sidebar-donate" href="<?= arena_escape(monetize_donate_url()) ?>" target="_blank" rel="noopener">Donate</a>
                <?php endif; ?>
                <button class="sidebar-link theme-toggle" type="button" data-theme-toggle aria-label="Switch color theme">
                    <svg class="theme-icon theme-icon-sun" aria-hidden="true"><use href="assets/icons.svg#icon-sun"></use></svg>
                    <svg class="theme-icon theme-icon-moon" aria-hidden="true"><use href="assets/icons.svg#icon-moon"></use></svg>
                    <span class="theme-label-light">Light mode</span>
                    <span class="theme-label-dark">Dark mode</span>
                </button>
            </div>
        </aside>

        <button class="sidebar-scrim" type="button" data-sidebar-close aria-label="Close navigation"></button>

        <div class="app-main">
            <header class="mobile-header">
                <button class="icon-button" type="button" data-sidebar-open aria-label="Open navigation">
                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-menu"></use></svg>
                </button>
                <a class="mobile-brand" href="index.php" aria-label="chataiopensource.com home">
                    <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 17.5 9.5 13 5 8.5M12.5 15.5h6.5"/></svg></span>
                    <span>chataiopensource<span class="brand-dot" aria-hidden="true">.</span></span>
                    <span class="brand-badge">com</span>
                </a>
                <button class="icon-button" type="button" data-theme-toggle aria-label="Switch color theme">
                    <svg class="theme-icon theme-icon-sun" aria-hidden="true"><use href="assets/icons.svg#icon-sun"></use></svg>
                    <svg class="theme-icon theme-icon-moon" aria-hidden="true"><use href="assets/icons.svg#icon-moon"></use></svg>
                </button>
            </header>
<?php
    }
}

if (!function_exists('arena_foot')) {
    function arena_foot(): void
    {
        ?>
        </div>
    </div>

    <footer class="site-footer">
        <div class="footer-content">
            <div class="footer-section">
                <p class="footer-title">chataiopensource.com</p>
                <p>Open-source AI model comparison platform</p>
                <p><a href="mailto:contact@chataiopensource.com">contact@chataiopensource.com</a></p>
            </div>
            <div class="footer-section">
                <p class="footer-title">Legal</p>
                <nav class="footer-nav">
                    <a href="privacy.php">
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-shield"></use></svg>
                        Privacy Policy
                    </a>
                    <a href="terms.php">
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-book"></use></svg>
                        Terms of Service
                    </a>
                    <a href="LICENSE">
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-external"></use></svg>
                        MIT License
                    </a>
                </nav>
            </div>
            <div class="footer-section">
                <p class="footer-title">Resources</p>
                <nav class="footer-nav">
                    <a href="about.php">About</a>
                    <a href="contact.php">Contact</a>
                    <a href="how-it-works.php">How it works</a>
                    <a href="faq.php">FAQ</a>
                </nav>
            </div>
        </div>
        <div class="footer-bottom">
            <p>&copy; 2026 chataiopensource.com. Licensed under MIT License.</p>
        </div>
    </footer>

    <dialog class="search-dialog" id="history-search-dialog" aria-labelledby="search-dialog-title">
        <form method="dialog" class="search-dialog-shell">
            <div class="search-input-wrap">
                <svg aria-hidden="true"><use href="assets/icons.svg#icon-search"></use></svg>
                <label class="sr-only" id="search-dialog-title" for="history-search-input">Search battle history</label>
                <input id="history-search-input" type="search" placeholder="Search your battles…" autocomplete="off">
                <button class="icon-button" value="cancel" aria-label="Close search"><svg aria-hidden="true"><use href="assets/icons.svg#icon-x"></use></svg></button>
            </div>
            <div class="search-results" id="history-search-results"></div>
            <div class="search-footer"><span><kbd>↑</kbd><kbd>↓</kbd> to navigate</span><span><kbd>Esc</kbd> to close</span></div>
        </form>
    </dialog>

    <div class="toast-region" id="toast-region" aria-live="polite" aria-atomic="true"></div>

    <?php
    // Consent banner for third-party advertising & analytics. The ad tag is
    // deferred behind this gate on the pages that opt in, so the banner is a
    // lightweight, privacy-respecting choice: we record it in localStorage and
    // only then allow the ad scripts to run. It is rendered on every page by
    // the shared shell.
    $banner = '<dialog class="consent-dialog" id="consent-dialog" aria-labelledby="consent-title">'
        . '<div class="consent-shell">'
        . '<h2 id="consent-title">Your privacy</h2>'
        . '<p>We use cookies and a third-party advertising network to keep the site free. '
        . 'You can accept, or decline and we will not load the ad scripts.</p>'
        . '<div class="consent-actions">'
        . '<button type="button" class="button button-primary" data-consent="accept">Accept</button>'
        . '<button type="button" class="button button-secondary" data-consent="decline">Decline</button>'
        . '</div></div></dialog>';
    echo $banner;
    ?>
</body>
</html>
<?php
    }
}
