<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Search models — chataiopensource.com',
    'Find models by name, org, or provider.',
    'page-battle',
    ['assets/app.js', 'assets/search.js'],
    'models',
    '',
    true
);
arena_sidebar('models');
?>
            <main class="page-content search-page" id="main-content">
                <div class="page-width">
                    <header class="page-hero compact">
                        <p class="page-eyebrow">Search</p>
                        <h1>Find a model</h1>
                        <p>Filter the arena roster, then open a Direct Chat or Side-by-Side battle.</p>
                    </header>
                    <form class="search-bar" id="search-form" role="search">
                        <label class="sr-only" for="q">Search models, orgs, and providers</label>
                        <input type="search" id="q" name="q" placeholder="Search models, orgs, providers…"
                               autocomplete="off" spellcheck="false" enterkeyhint="search"
                               aria-describedby="model-count">
                    </form>
                    <div class="search-toolbar">
                        <div class="filter-group">
                            <label class="ready-filter" for="ready-only">
                                <input type="checkbox" id="ready-only">
                                <span>Ready only</span>
                            </label>
                            <label class="ready-filter" for="active-only">
                                <input type="checkbox" id="active-only" checked>
                                <span>Active only</span>
                            </label>
                            <label class="filter-field" for="filter-provider">Provider
                                <select id="filter-provider">
                                    <option value="">All providers</option>
                                </select>
                            </label>
                            <label class="filter-field" for="filter-type">Type
                                <select id="filter-type">
                                    <option value="">All types</option>
                                    <option value="chat">Chat</option>
                                    <option value="router">Router</option>
                                    <option value="image">Image</option>
                                    <option value="video">Video</option>
                                </select>
                            </label>
                            <label class="filter-field" for="filter-price">Price
                                <select id="filter-price">
                                    <option value="">Any price</option>
                                    <option value="0">Free only</option>
                                </select>
                            </label>
                        </div>
                        <div class="sort-group">
                            <label for="sort-select">Sort by:</label>
                            <select id="sort-select">
                                <option value="elo">Elo rating</option>
                                <option value="name">Name</option>
                                <option value="battles">Battles</option>
                                <option value="winrate">Win rate</option>
                            </select>
                        </div>
                        <span class="search-count" id="model-count" role="status">Loading models…</span>
                    </div>
                    <div class="model-grid" id="model-grid">
                        <p class="muted">Loading models…</p>
                    </div>
                </div>
            </main>
<?php
arena_foot();