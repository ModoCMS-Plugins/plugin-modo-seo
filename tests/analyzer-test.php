<?php
/**
 * Plain-PHP smoke test for ModoSeo_Analyzer.
 *
 * Run with: php plugin-modo-seo/tests/analyzer-test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../modo-seo.php';

$failures = 0;

function mseo_check(string $name, bool $condition, string $detail = ''): void
{
    global $failures;

    if ($condition) {
        echo "PASS  {$name}" . PHP_EOL;
        return;
    }

    $failures++;
    echo "FAIL  {$name}" . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
}

function mseo_check_status(array $checks, string $key, string $expected): bool
{
    foreach ($checks as $check) {
        if (($check['key'] ?? '') === $key) {
            return (string) ($check['status'] ?? '') === $expected;
        }
    }

    return false;
}

// --- A well-optimised document -------------------------------------------

$longParagraph = '<p>This SEO guide explains how to configure metadata, schema and internal links in Modo CMS. '
    . str_repeat('Search visibility helps readers find useful content. ', 60)
    . '</p>';

$goodPage = [
    'id'               => 1,
    'title'            => 'Complete SEO guide for Modo CMS',
    'slug'             => 'complete-seo-guide-modo-cms',
    'meta_title'       => 'Complete SEO guide for Modo CMS',
    'meta_description' => str_pad('A practical SEO guide for Modo CMS.', 140, ' useful'),
    'content'          => '<p>This SEO guide covers the basics.</p>'
        . '<h2>Why SEO matters</h2>'
        . $longParagraph
        . '<p><a href="/blog">Internal link</a> and <a href="https://example.com/resource">external source</a>.</p>'
        . '<p><img src="/media/example.jpg" alt="Example screenshot"></p>',
    'type'             => 'post',
    'status'           => 'published',
];
$goodMeta = ['focus_keyword' => 'SEO'];

$good = ModoSeo_Analyzer::analyze($goodPage, $goodMeta);

mseo_check('score is inside 0–100', $good['score'] >= 0 && $good['score'] <= 100, (string) $good['score']);
mseo_check('optimised page scores at least 80', $good['score'] >= 80, (string) $good['score']);
mseo_check('all 14 checks are present', count($good['checks']) === 14, (string) count($good['checks']));
mseo_check('title length passes', mseo_check_status($good['checks'], 'title_length', 'pass'));
mseo_check('description length passes', mseo_check_status($good['checks'], 'description_length', 'pass'));
mseo_check('keyword is found in slug', mseo_check_status($good['checks'], 'keyword_slug', 'pass'));
mseo_check('keyword is found in first paragraph', mseo_check_status($good['checks'], 'keyword_first_paragraph', 'pass'));
mseo_check('images have alt text', ($good['stats']['missing_alt'] ?? -1) === 0);
mseo_check('link stats count both kinds', ($good['stats']['internal_links'] ?? 0) >= 1 && ($good['stats']['external_links'] ?? 0) >= 1);

// --- A deliberately weak document ---------------------------------------

$poorPage = [
    'id'               => 2,
    'title'            => 'Hi',
    'slug'             => str_repeat('very-long-slug-', 12),
    'meta_title'       => 'Hi',
    'meta_description' => '',
    'content'          => '<h1>Hi</h1><p>Short.</p><img src="/media/no-alt.jpg">',
    'type'             => 'page',
    'status'           => 'draft',
];
$poorMeta = ['focus_keyword' => 'missingkeyword'];

$poor = ModoSeo_Analyzer::analyze($poorPage, $poorMeta);

mseo_check('weak page scores lower than optimised page', $poor['score'] < $good['score'], $poor['score'] . ' vs ' . $good['score']);
mseo_check('weak page scores below 50', $poor['score'] < 50, (string) $poor['score']);
mseo_check('short title is an issue', mseo_check_status($poor['checks'], 'title_length', 'issue'));
mseo_check('missing description is an issue', mseo_check_status($poor['checks'], 'description_length', 'issue'));
mseo_check('keyword missing from title is an issue', mseo_check_status($poor['checks'], 'keyword_title', 'issue'));
mseo_check('long slug is an issue', mseo_check_status($poor['checks'], 'slug_length', 'issue'));
mseo_check('missing alt text is detected', ($poor['stats']['missing_alt'] ?? 0) === 1, (string) ($poor['stats']['missing_alt'] ?? -1));
mseo_check('word count is detected', ($poor['stats']['words'] ?? 0) > 0);

// --- Edge cases ----------------------------------------------------------

$empty = ModoSeo_Analyzer::analyze(['title' => '', 'slug' => '', 'content' => ''], []);
mseo_check('empty document stays in range', $empty['score'] >= 0 && $empty['score'] <= 100, (string) $empty['score']);
mseo_check('empty document reports a missing title', mseo_check_status($empty['checks'], 'title_length', 'issue'));
mseo_check('empty document reports a missing focus keyword', mseo_check_status($empty['checks'], 'focus_keyword', 'warning'));

echo PHP_EOL;
if ($failures === 0) {
    echo 'All analyzer tests passed.' . PHP_EOL;
    exit(0);
}

echo $failures . ' test(s) failed.' . PHP_EOL;
exit(1);
