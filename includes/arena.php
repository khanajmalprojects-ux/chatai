<?php
declare(strict_types=1);

/**
 * chataiopensource - arena registry (LMArena parity).
 *
 * LMArena runs separate ranked arenas per modality: text, code, webdev,
 * vision, search, text-to-image, image-edit, text-to-video. This file is the
 * single source of truth for those slugs so pages, APIs, the leaderboard and
 * the DB migration stay in sync. No DB access here - the `arenas` table is
 * seeded from this registry by the migration.
 */

if (!function_exists('arena_registry')) {
    /**
     * @return list<array{slug:string,label:string,modality:string,ranked:bool,description:string,icon:string,sort_order:int}>
     */
    function arena_registry(): array
    {
        return [
            ['slug' => 'text', 'label' => 'Text Arena', 'modality' => 'text', 'ranked' => true,
             'description' => 'General conversation: writing, reasoning, questions.', 'icon' => 'chat', 'sort_order' => 1],
            ['slug' => 'code', 'label' => 'Code Arena', 'modality' => 'text', 'ranked' => true,
             'description' => 'Generating and fixing programming code.', 'icon' => 'code', 'sort_order' => 10],
            ['slug' => 'webdev', 'label' => 'WebDev Arena', 'modality' => 'text', 'ranked' => true,
             'description' => 'Building working web interfaces and mini apps.', 'icon' => 'columns', 'sort_order' => 20],
            ['slug' => 'copilot', 'label' => 'Copilot Arena', 'modality' => 'text', 'ranked' => true,
             'description' => 'Multi-turn pair programming: iterate on code together.', 'icon' => 'chat', 'sort_order' => 25],
            ['slug' => 'vision', 'label' => 'Vision Arena', 'modality' => 'vision', 'ranked' => true,
             'description' => 'Understanding images supplied with the question.', 'icon' => 'sparkles', 'sort_order' => 30],
            ['slug' => 'search', 'label' => 'Search Arena', 'modality' => 'text', 'ranked' => true,
             'description' => 'Answers grounded in real-time web search with citations.', 'icon' => 'search', 'sort_order' => 40],
            ['slug' => 'document', 'label' => 'Document Arena', 'modality' => 'text', 'ranked' => true,
             'description' => 'Q&A over pasted documents and long context.', 'icon' => 'book', 'sort_order' => 45],
            ['slug' => 'image', 'label' => 'Text-to-Image', 'modality' => 'image', 'ranked' => true,
             'description' => 'AI image generation from written instructions.', 'icon' => 'pen', 'sort_order' => 50],
            ['slug' => 'image-edit', 'label' => 'Image Edit', 'modality' => 'image', 'ranked' => true,
             'description' => 'Single- and multi-image editing from instructions.', 'icon' => 'edit', 'sort_order' => 60],
            ['slug' => 'video', 'label' => 'Text-to-Video', 'modality' => 'video', 'ranked' => true,
             'description' => 'Generating video from text or from images.', 'icon' => 'swords', 'sort_order' => 70],
            ['slug' => 'agents', 'label' => 'Agent Arena', 'modality' => 'text', 'ranked' => true,
             'description' => 'Autonomous agents work a goal with tools, blind side-by-side.', 'icon' => 'sparkles', 'sort_order' => 80],
            ['slug' => 'audio', 'label' => 'Audio Arena', 'modality' => 'audio', 'ranked' => true,
             'description' => 'Compare responses to audio prompts.', 'icon' => 'music', 'sort_order' => 90],
        ];
    }
}

if (!function_exists('arena_slugs')) {
    /** @return list<string> */
    function arena_slugs(): array
    {
        return array_column(arena_registry(), 'slug');
    }
}

if (!function_exists('arena_get')) {
    /** @return array{slug:string,label:string,modality:string,ranked:bool,description:string,icon:string,sort_order:int}|null */
    function arena_get(string $slug): ?array
    {
        $slug = strtolower(trim($slug));
        foreach (arena_registry() as $arena) {
            if ($arena['slug'] === $slug) {
                return $arena;
            }
        }
        return null;
    }
}

if (!function_exists('arena_is_valid')) {
    function arena_is_valid(string $slug): bool
    {
        return arena_get($slug) !== null;
    }
}

if (!function_exists('arena_modality')) {
    function arena_modality(string $slug): string
    {
        return arena_get($slug)['modality'] ?? 'text';
    }
}

if (!function_exists('arena_is_ranked')) {
    function arena_is_ranked(string $slug): bool
    {
        return arena_get($slug)['ranked'] ?? ($slug !== 'unranked');
    }
}

if (!function_exists('arena_normalize')) {
    function arena_normalize(mixed $value): string
    {
        $slug = strtolower(trim((string) $value));
        return arena_is_valid($slug) ? $slug : 'text';
    }
}

if (!function_exists('arena_supports_media')) {
    /** Vision / image-edit / audio accept uploads; image / video produce media. */
    function arena_supports_media(string $slug): bool
    {
        return in_array(arena_modality($slug), ['vision', 'image', 'video', 'audio'], true);
    }
}

if (!function_exists('prompt_limit_for_arena')) {
    /**
     * Max prompt characters accepted for one turn in an arena.
     *
     * The Document arena is the long-context arena: pasting a whole document
     * is the entire point, so it allows ~15k tokens. Everywhere else the cap
     * is ~2k tokens, which comfortably covers a pasted snippet while keeping
     * free-tier spend bounded (a battle sends the prompt to two models).
     *
     * This is the single source of truth. api/chat.php enforces it
     * server-side, api/config.php publishes it, and the composer templates
     * render maxlength from it, so the three can never disagree.
     */
    function prompt_limit_for_arena(string $arena): int
    {
        return arena_normalize($arena) === 'document' ? 60000 : 8000;
    }
}
