<?php
/**
 * Probe llm_extract_text against the response shapes the free providers
 * actually return, especially the reasoning-model ones that report
 * content:"" with the real text in a sibling field.
 *
 * Run: php tests/probe_reasoning.php
 */
require_once __DIR__ . '/../includes/llm.php';

$cases = [
    'gpt-oss truncated (content empty, reasoning set)' => [
        'choices' => [[
            'finish_reason' => 'length',
            'message' => ['role' => 'assistant', 'content' => '', 'reasoning' => 'The user wants exactly OK. Must obey.'],
        ]],
    ],
    'deepseek-r1 style (reasoning_content)' => [
        'choices' => [[
            'message' => ['content' => '', 'reasoning_content' => 'Step 1: parse. Step 2: answer.'],
        ]],
    ],
    'thinking field' => [
        'choices' => [['message' => ['content' => '', 'thinking' => 'pondering the tradeoffs']]],
    ],
    'normal model (content only)' => [
        'choices' => [['message' => ['content' => 'OK']]],
    ],
    'content must win over reasoning' => [
        'choices' => [['message' => ['content' => 'Final answer.', 'reasoning' => 'hidden chain']]],
    ],
    'content blocks array' => [
        'choices' => [['message' => ['content' => [['type' => 'text', 'text' => 'block text']]]]],
    ],
    'legacy completions shape' => [
        'choices' => [['text' => 'legacy text']],
    ],
    'gemini candidates shape' => [
        'candidates' => [['content' => ['parts' => [['text' => 'gemini text']]]]],
    ],
    'truly empty' => [
        'choices' => [['message' => ['content' => '']]],
    ],
    'no message at all' => [
        'error' => ['message' => 'boom'],
    ],
];

$expectations = [
    'gpt-oss truncated (content empty, reasoning set)' => 'The user wants exactly OK. Must obey.',
    'deepseek-r1 style (reasoning_content)' => 'Step 1: parse. Step 2: answer.',
    'thinking field' => 'pondering the tradeoffs',
    'normal model (content only)' => 'OK',
    'content must win over reasoning' => 'Final answer.',
    'content blocks array' => 'block text',
    'legacy completions shape' => 'legacy text',
    'gemini candidates shape' => 'gemini text',
    'truly empty' => '',
    'no message at all' => '',
];

$fail = 0;
foreach ($cases as $label => $body) {
    $got = llm_extract_text($body);
    $want = $expectations[$label];
    $ok = $got === $want;
    if (!$ok) {
        $fail++;
    }
    printf("  %-6s %-46s -> %s\n", $ok ? 'PASS' : 'FAIL', $label, var_export($got, true));
    if (!$ok) {
        printf("         expected: %s\n", var_export($want, true));
    }
}

printf("\n%s\n", $fail === 0
    ? 'All ' . count($cases) . ' extraction cases passed.'
    : $fail . ' of ' . count($cases) . ' failed.');
exit($fail === 0 ? 0 : 1);
