<?php
/**
 * Read-only view model for one shared battle (battle.php?id=N).
 *
 * Everything here only reads. A share link can be opened any number of times
 * without moving a rating, so the loader must never write.
 */

if (!function_exists('share_load_battle')) {
    /**
     * Everything the share template needs, or an empty shape when the battle
     * does not exist.
     *
     * A database that cannot be read at all (dbAvailable=false) is
     * distinguishable from a battle that is merely absent (dbAvailable=true
     * with an empty battle): the first is the operator's problem and the
     * second is a dead link, and they should not look the same.
     *
     * @return array{battle:array<string,mixed>,turns:list<array<string,mixed>>,model_a:array<string,mixed>|null,model_b:array<string,mixed>|null,reasons:list<string>,voted:bool,dbAvailable:bool}
     */
    function share_load_battle(int $id): array
    {
        $empty = [
            'battle'      => [],
            'turns'       => [],
            'model_a'     => null,
            'model_b'     => null,
            'reasons'     => [],
            'voted'       => false,
            'dbAvailable' => false,
        ];

        if ($id <= 0 || !db_is_ready()) {
            return $empty;
        }

        try {
            $stmt = db()->prepare(
                'SELECT v.*,
                        a.name AS a_name, a.provider AS a_provider, a.org AS a_org,
                        a.license AS a_license, a.elo_rating AS a_elo,
                        a.is_codename AS a_is_codename, a.codename_label AS a_codename_label,
                        b.name AS b_name, b.provider AS b_provider, b.org AS b_org,
                        b.license AS b_license, b.elo_rating AS b_elo,
                        b.is_codename AS b_is_codename, b.codename_label AS b_codename_label
                   FROM votes v
                   LEFT JOIN models a ON a.id = v.model_a_id
                   LEFT JOIN models b ON b.id = v.model_b_id
                  WHERE v.id = :id
                  LIMIT 1'
            );
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
        } catch (Throwable) {
            return $empty;
        }

        if ($row === false) {
            // The query ran — the battle is simply absent. Say so rather than
            // blaming the database.
            $empty['dbAvailable'] = true;
            return $empty;
        }

        $build = static function (string $p) use ($row): ?array {
            $name = (string) ($row[$p . '_name'] ?? '');
            if ($name === '') {
                return null;
            }
            // Codename-aware: the share page must never leak a pre-release
            // identity, even after the vote.
            $model = [
                'name' => $name,
                'is_codename' => $row[$p . '_is_codename'] ?? 0,
                'codename_label' => $row[$p . '_codename_label'] ?? '',
            ];
            return [
                'name'     => model_display_name($model),
                'provider' => (string) ($row[$p . '_provider'] ?? ''),
                'org'      => (string) ($row[$p . '_org'] ?? ''),
                'license'  => (string) ($row[$p . '_license'] ?? ''),
                'elo'      => (float) ($row[$p . '_elo'] ?? 0),
            ];
        };

        $turns = fetch_battle_turns($id);
        if ($turns === []) {
            // Older battles predate battle_turns, and the votes row still carries the
            // opening exchange. One synthetic turn keeps the template uniform.
            $turns = [[
                'turn_index' => 1,
                'prompt'     => (string) ($row['prompt'] ?? ''),
                'response_a' => $row['response_a'] ?? null,
                'response_b' => $row['response_b'] ?? null,
                'error_a'    => null,
                'error_b'    => null,
            ]];
        }

        $reasons = [];
        try {
            $fb = db()->prepare(
                'SELECT r.label AS label
                   FROM vote_feedback f
                   JOIN vote_reasons r ON r.slug = f.reason_slug
                  WHERE f.vote_id = :id
                  ORDER BY r.sort_order, r.id'
            );
            $fb->execute([':id' => $id]);
            foreach ($fb->fetchAll() as $reason) {
                $label = (string) $reason['label'];
                if ($label !== '') {
                    $reasons[] = $label;
                }
            }
        } catch (Throwable) {
            $reasons = [];
        }

        return [
            'battle'      => $row,
            'turns'       => $turns,
            'model_a'     => $build('a'),
            'model_b'     => $build('b'),
            'reasons'     => $reasons,
            'voted'       => battle_is_voted($row),
            'dbAvailable' => true,
        ];
    }
}

if (!function_exists('share_identity_for')) {
    /**
     * "Anonymous A" or the real name, depending on whether the vote is in.
     *
     * The caller passes $voted explicitly so that every place a model is named
     * has to make the reveal decision rather than assuming it. This mirrors
     * the rule api/reveal.php enforces: no identities before a vote.
     *
     * @param array<string,mixed>|null $model
     * @return array{mark:string,name:string,subtitle:string}
     */
    function share_identity_for(?array $model, string $side, bool $voted): array
    {
        if (!$voted) {
            return [
                'mark'     => $side,
                'name'     => 'Anonymous ' . $side,
                'subtitle' => 'Identity hidden until the vote is cast',
            ];
        }
        if ($model === null) {
            return [
                'mark'     => $side,
                'name'     => 'Model ' . $side,
                'subtitle' => 'This model is no longer in the arena',
            ];
        }
        $initials = '';
        foreach (array_slice(array_filter(preg_split('/[\s\/_-]+/', $model['name']) ?: []), 0, 2) as $part) {
            $initials .= strtoupper(substr($part, 0, 1));
        }
        return [
            'mark'     => $initials !== '' ? $initials : $side,
            'name'     => $model['name'],
            'subtitle' => trim(implode(' · ', array_filter([$model['org'] !== '' ? $model['org'] : $model['provider'], $model['license']]))),
        ];
    }
}

if (!function_exists('share_verdict')) {
    /**
     * Which side won, as a short phrase. '' when the battle is unfinished.
     *
     * @param array<string,mixed> $battle
     */
    function share_verdict(array $battle, bool $voted): string
    {
        if (!$voted || $battle === []) {
            return '';
        }
        if ((int) ($battle['both_bad'] ?? 0) === 1) {
            return 'Both responses were flagged as unusable. Neither model was rated.';
        }
        $winner = $battle['winner_id'] ?? null;
        if ($winner === null || $winner === '') {
            return 'Judged a tie. Neither model gained.';
        }
        return (string) $winner === (string) $battle['model_a_id'] ? 'Response A won the vote.' : 'Response B won the vote.';
    }
}
