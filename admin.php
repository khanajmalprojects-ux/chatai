<?php
/**
 * The admin console was removed from the product (see shell.php's sidebar and
 * the removal of the admin UI). This page remains as a stub so stale links and
 * the page list in tests/run.php keep resolving; it exposes nothing.
 */
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Admin · chataiopensource.com',
    'The admin console has been removed.',
    'page-battle',
    ['assets/app.js'],
    'admin'
);
arena_sidebar('admin');
?>
            <main class="page-content admin-page" id="main-content">
                <div class="page-width">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-settings"></use></svg>System administration</p>
                        <h1>Admin console removed</h1>
                        <p>The admin panel is no longer part of the app. Model and access-code management now happens through deployment configuration, not this site.</p>
                    </header>
                </div>
            </main>
<?php arena_foot(); ?>
