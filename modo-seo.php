<?php
/**
 * Plugin Name: Modo SEO
 * Description: Meta robots, słowo kluczowe, Twitter Cards, schema.org JSON-LD oraz audyt SEO treści dla Modo CMS. Bez zewnętrznych usług i CDN.
 * Version: 1.0.0
 * Author: multicolor-rgb
 * Author URI: https://ko-fi.com/multicolorplugins
 * Plugin URI: https://github.com/ModoCMS-Plugins/plugin-modo-seo
 * Text Domain: modo-seo
 * Credits: MetaRobots by Mike Henken; BetterSEO by CE Team (functional inspiration).
 *
 * @package ModoSeo
 */

declare(strict_types=1);

if (!defined('MODO_SEO_VERSION')) {
    define('MODO_SEO_VERSION', '1.0.0');
    define('MODO_SEO_ID', 'modo-seo');
    define('MODO_SEO_DIR', __DIR__);
}

// Modo 3.2 admin/page-edit.php and snippets.php still check for a global
// "Hooks" class before firing admin-edit-form. Alias Core\Hooks so editor
// panels work without patching the core.
if (!class_exists('Hooks') && class_exists('\Core\Hooks')) {
    class_alias('\Core\Hooks', 'Hooks');
}

/**
 * Translation layer for Modo SEO.
 */
if (!class_exists('ModoSeo_I18n')) {

    final class ModoSeo_I18n
    {
        /** @var array<string,array<string,string>> */
        private static array $dictionaries = [];

        /** @var array<string,bool> */
        private static array $loaded = [];

        public static function locale(): string
        {
            $locale = '';
            if (class_exists('\Core\I18n')) {
                $locale = defined('IN_ADMIN') && IN_ADMIN === true
                    ? (string) \Core\I18n::getAdminLocale()
                    : (string) \Core\I18n::getLocale();
            }

            $locale = strtolower((string) preg_replace('/[^a-z0-9_-]/i', '', $locale));
            if (str_starts_with($locale, 'pl')) {
                return 'pl';
            }
            if (str_starts_with($locale, 'en')) {
                return 'en';
            }

            return 'en';
        }

        /** @return array<string,string> */
        private static function dictionary(string $locale): array
        {
            if (isset(self::$loaded[$locale])) {
                return self::$dictionaries[$locale] ?? [];
            }

            $data = [];
            $directories = [
                MODO_SEO_DIR . '/assets/lang/',
                MODO_SEO_DIR . '/lang/',
            ];

            foreach ($directories as $directory) {
                $file = $directory . $locale . '.php';
                if (is_file($file)) {
                    $tmp = include $file;
                    if (is_array($tmp)) {
                        $data = $tmp;
                    }
                    break;
                }
            }

            if ($locale !== 'en') {
                foreach ($directories as $directory) {
                    $file = $directory . 'en.php';
                    if (is_file($file)) {
                        $tmp = include $file;
                        if (is_array($tmp)) {
                            $data += $tmp;
                        }
                        break;
                    }
                }
            }

            self::$loaded[$locale] = true;
            self::$dictionaries[$locale] = $data;

            return $data;
        }

        /** @param array<int,string|int|float> $args */
        public static function t(string $key, array $args = []): string
        {
            $dictionary = self::dictionary(self::locale());
            $value = isset($dictionary[$key]) && is_string($dictionary[$key]) && $dictionary[$key] !== ''
                ? $dictionary[$key]
                : $key;

            if ($args !== []) {
                try {
                    $value = vsprintf($value, $args);
                } catch (\Throwable $e) {
                    $value = $key;
                }
            }

            return $value;
        }

        /** @param array<int,string|int|float> $args */
        public static function e(string $key, array $args = []): void
        {
            echo htmlspecialchars(self::t($key, $args), ENT_QUOTES, 'UTF-8');
        }
    }
}

/**
 * Persistence layer for Modo SEO.
 */
if (!class_exists('ModoSeo_Repo')) {

    final class ModoSeo_Repo
    {
        private static bool $schemaChecked = false;

        public static function db(): ?\PDO
        {
            try {
                return \Core\Database::getConnection();
            } catch (\Throwable $e) {
                ModoSeo::log($e, 'Modo SEO: database connection failed');
                return null;
            }
        }

        public static function ensureTables(): void
        {
            if (self::$schemaChecked) {
                return;
            }
            self::$schemaChecked = true;

            $db = self::db();
            if (!$db) {
                return;
            }

            try {
                $db->exec("CREATE TABLE IF NOT EXISTS " . ModoSeo::TABLE . " (
                    page_id INTEGER PRIMARY KEY REFERENCES pages(id) ON DELETE CASCADE,
                    focus_keyword TEXT,
                    robots TEXT DEFAULT 'index,follow',
                    og_title TEXT,
                    og_description TEXT,
                    og_image TEXT,
                    schema_type TEXT,
                    score INTEGER,
                    analyzed_at DATETIME
                )");
                $db->exec("CREATE INDEX IF NOT EXISTS idx_modo_seo_score ON " . ModoSeo::TABLE . "(score)");

                $version = (string) ModoSeo::opt('schema_version', '0');
                if (version_compare($version, ModoSeo::SCHEMA_VERSION, '<')) {
                    ModoSeo::setOption('schema_version', ModoSeo::SCHEMA_VERSION);
                }
            } catch (\Throwable $e) {
                ModoSeo::log($e, 'Modo SEO: schema creation failed');
            }
        }

        /** @return array<string,mixed>|null */
        public static function getMeta(int $pageId): ?array
        {
            $db = self::db();
            if (!$db || $pageId <= 0) {
                return null;
            }

            try {
                $stmt = $db->prepare("SELECT * FROM " . ModoSeo::TABLE . " WHERE page_id = :id LIMIT 1");
                $stmt->execute([':id' => $pageId]);
                $row = $stmt->fetch();

                return $row ?: null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        /** @param array<string,mixed> $fields */
        public static function saveMeta(int $pageId, array $fields): void
        {
            $db = self::db();
            if (!$db || $pageId <= 0) {
                return;
            }

            try {
                $stmt = $db->prepare("
                    INSERT INTO " . ModoSeo::TABLE . "
                        (page_id, focus_keyword, robots, og_title, og_description, og_image, schema_type, score, analyzed_at)
                    VALUES
                        (:page_id, :focus_keyword, :robots, :og_title, :og_description, :og_image, :schema_type, NULL, NULL)
                    ON CONFLICT(page_id) DO UPDATE SET
                        focus_keyword = excluded.focus_keyword,
                        robots = excluded.robots,
                        og_title = excluded.og_title,
                        og_description = excluded.og_description,
                        og_image = excluded.og_image,
                        schema_type = excluded.schema_type
                ");
                $stmt->execute([
                    ':page_id'        => $pageId,
                    ':focus_keyword'  => (string) ($fields['focus_keyword'] ?? ''),
                    ':robots'         => (string) ($fields['robots'] ?? 'index,follow'),
                    ':og_title'       => (string) ($fields['og_title'] ?? ''),
                    ':og_description' => (string) ($fields['og_description'] ?? ''),
                    ':og_image'       => (string) ($fields['og_image'] ?? ''),
                    ':schema_type'    => (string) ($fields['schema_type'] ?? 'auto'),
                ]);
            } catch (\Throwable $e) {
                ModoSeo::log($e, 'Modo SEO: saving meta failed');
            }
        }

        public static function saveScore(int $pageId, int $score, string $analyzedAt): void
        {
            $db = self::db();
            if (!$db || $pageId <= 0) {
                return;
            }

            try {
                $stmt = $db->prepare("
                    INSERT INTO " . ModoSeo::TABLE . " (page_id, score, analyzed_at)
                    VALUES (:page_id, :score, :analyzed_at)
                    ON CONFLICT(page_id) DO UPDATE SET
                        score = excluded.score,
                        analyzed_at = excluded.analyzed_at
                ");
                $stmt->execute([
                    ':page_id'     => $pageId,
                    ':score'       => max(0, min(100, $score)),
                    ':analyzed_at' => $analyzedAt,
                ]);
            } catch (\Throwable $e) {
                ModoSeo::log($e, 'Modo SEO: saving score failed');
            }
        }

        /** @return array<int,array<string,mixed>> */
        public static function weakest(array $types, int $limit = 3): array
        {
            $db = self::db();
            if (!$db) {
                return [];
            }

            $types = self::normalizeTypes($types);
            $placeholders = implode(',', array_fill(0, count($types), '?'));

            try {
                $stmt = $db->prepare("
                    SELECT p.id, p.title, p.slug, p.type, m.score
                    FROM " . ModoSeo::TABLE . " m
                    JOIN pages p ON p.id = m.page_id
                    WHERE m.score IS NOT NULL AND p.deleted_at IS NULL
                      AND p.type IN ($placeholders)
                    ORDER BY m.score ASC, p.title ASC
                    LIMIT " . max(1, min(20, $limit)) . "
                ");
                $stmt->execute($types);

                return $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                return [];
            }
        }

        public static function averageScore(array $types): ?float
        {
            $db = self::db();
            if (!$db) {
                return null;
            }

            $types = self::normalizeTypes($types);
            $placeholders = implode(',', array_fill(0, count($types), '?'));

            try {
                $stmt = $db->prepare("
                    SELECT AVG(m.score)
                    FROM " . ModoSeo::TABLE . " m
                    JOIN pages p ON p.id = m.page_id
                    WHERE m.score IS NOT NULL AND p.deleted_at IS NULL
                      AND p.type IN ($placeholders)
                ");
                $stmt->execute($types);
                $value = $stmt->fetchColumn();

                return $value === false || $value === null ? null : (float) $value;
            } catch (\Throwable $e) {
                return null;
            }
        }

        /**
         * @return array{total:int,analyzed:int,average:?float}
         */
        public static function auditSummary(array $types): array
        {
            $db = self::db();
            if (!$db) {
                return ['total' => 0, 'analyzed' => 0, 'average' => null];
            }

            $types = self::normalizeTypes($types);
            $placeholders = implode(',', array_fill(0, count($types), '?'));

            try {
                $stmt = $db->prepare("
                    SELECT COUNT(*) AS total,
                           SUM(CASE WHEN m.score IS NOT NULL THEN 1 ELSE 0 END) AS analyzed,
                           AVG(CASE WHEN m.score IS NOT NULL THEN m.score END) AS average
                    FROM pages p
                    LEFT JOIN " . ModoSeo::TABLE . " m ON m.page_id = p.id
                    WHERE p.deleted_at IS NULL AND p.type IN ($placeholders)
                ");
                $stmt->execute($types);
                $row = $stmt->fetch() ?: [];

                return [
                    'total'    => (int) ($row['total'] ?? 0),
                    'analyzed' => (int) ($row['analyzed'] ?? 0),
                    'average'  => isset($row['average']) && $row['average'] !== null ? (float) $row['average'] : null,
                ];
            } catch (\Throwable $e) {
                return ['total' => 0, 'analyzed' => 0, 'average' => null];
            }
        }

        public static function auditCount(array $types, string $typeFilter, string $scoreFilter, string $q, int $good, int $warn): int
        {
            $db = self::db();
            if (!$db) {
                return 0;
            }

            $params = [];
            $where = self::auditWhere($types, $typeFilter, $scoreFilter, $q, $good, $warn, $params);

            try {
                $stmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM pages p
                    LEFT JOIN " . ModoSeo::TABLE . " m ON m.page_id = p.id
                    WHERE $where
                ");
                $stmt->execute($params);

                return (int) $stmt->fetchColumn();
            } catch (\Throwable $e) {
                return 0;
            }
        }

        /** @return array<int,array<string,mixed>> */
        public static function auditList(
            array $types,
            string $typeFilter,
            string $scoreFilter,
            string $q,
            int $good,
            int $warn,
            int $limit,
            int $offset
        ): array {
            $db = self::db();
            if (!$db) {
                return [];
            }

            $params = [];
            $where = self::auditWhere($types, $typeFilter, $scoreFilter, $q, $good, $warn, $params);
            $limit = max(1, min(100, $limit));
            $offset = max(0, $offset);

            try {
                $stmt = $db->prepare("
                    SELECT p.*,
                           m.score AS mseo_score,
                           m.analyzed_at AS mseo_analyzed_at,
                           m.focus_keyword AS mseo_focus_keyword,
                           m.robots AS mseo_robots,
                           m.og_description AS mseo_og_description
                    FROM pages p
                    LEFT JOIN " . ModoSeo::TABLE . " m ON m.page_id = p.id
                    WHERE $where
                    ORDER BY CASE WHEN m.score IS NULL THEN 1 ELSE 0 END, m.score ASC, p.title ASC
                    LIMIT $limit OFFSET $offset
                ");
                $stmt->execute($params);

                return $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                return [];
            }
        }

        /**
         * Scores every page/post from stored content. No HTTP requests are made.
         */
        public static function scanAll(array $types): int
        {
            $db = self::db();
            if (!$db) {
                return 0;
            }

            $types = self::normalizeTypes($types);
            $placeholders = implode(',', array_fill(0, count($types), '?'));
            $offset = 0;
            $batch = 200;
            $scanned = 0;
            $analyzedAt = date('Y-m-d H:i:s');

            while (true) {
                try {
                    $stmt = $db->prepare("
                        SELECT *
                        FROM pages
                        WHERE deleted_at IS NULL AND type IN ($placeholders)
                        ORDER BY id ASC
                        LIMIT $batch OFFSET $offset
                    ");
                    $stmt->execute($types);
                    $rows = $stmt->fetchAll() ?: [];
                } catch (\Throwable $e) {
                    ModoSeo::log($e, 'Modo SEO: audit scan query failed');
                    break;
                }

                if ($rows === []) {
                    break;
                }

                foreach ($rows as $row) {
                    $meta = self::getMeta((int) $row['id']) ?? [];
                    $result = ModoSeo_Analyzer::analyze($row, $meta);
                    self::saveScore((int) $row['id'], (int) $result['score'], $analyzedAt);
                    $scanned++;
                }

                $offset += $batch;
            }

            return $scanned;
        }

        /** @param array<int,string> $types @return array<int,string> */
        private static function normalizeTypes(array $types): array
        {
            $types = array_values(array_filter($types, static function ($type): bool {
                return in_array($type, ['page', 'post'], true);
            }));

            return $types !== [] ? $types : ['page', 'post'];
        }

        /** @param array<int,mixed> $params */
        private static function auditWhere(
            array $types,
            string $typeFilter,
            string $scoreFilter,
            string $q,
            int $good,
            int $warn,
            array &$params
        ): string {
            $types = self::normalizeTypes($types);
            $where = ['p.deleted_at IS NULL'];
            $where[] = 'p.type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
            foreach ($types as $type) {
                $params[] = $type;
            }

            if (in_array($typeFilter, ['page', 'post'], true)) {
                $where[] = 'p.type = ?';
                $params[] = $typeFilter;
            }

            if ($q !== '') {
                $where[] = '(p.title LIKE ? OR p.slug LIKE ?)';
                $like = '%' . $q . '%';
                $params[] = $like;
                $params[] = $like;
            }

            switch ($scoreFilter) {
                case 'good':
                    $where[] = 'm.score IS NOT NULL AND m.score >= ?';
                    $params[] = $good;
                    break;
                case 'warn':
                    $where[] = 'm.score IS NOT NULL AND m.score >= ? AND m.score < ?';
                    $params[] = $warn;
                    $params[] = $good;
                    break;
                case 'poor':
                    $where[] = 'm.score IS NOT NULL AND m.score < ?';
                    $params[] = $warn;
                    break;
                case 'unscanned':
                    $where[] = 'm.score IS NULL';
                    break;
            }

            return implode(' AND ', $where);
        }
    }
}

/**
 * Pure-PHP content analyzer. Public so it can be covered by the bundled test.
 */
if (!class_exists('ModoSeo_Analyzer')) {

    final class ModoSeo_Analyzer
    {
        /**
         * @param array<string,mixed> $page
         * @param array<string,mixed> $meta
         * @return array{score:int,checks:array<int,array<string,mixed>>,stats:array<string,int>}
         */
        public static function analyze(array $page, array $meta = []): array
        {
            $title = trim((string) ($page['meta_title'] ?? ''));
            if ($title === '') {
                $title = trim((string) ($page['title'] ?? ''));
            }

            $slug = trim((string) ($page['slug'] ?? ''));
            $keyword = trim((string) ($meta['focus_keyword'] ?? ''));

            $description = trim((string) ($page['meta_description'] ?? ''));
            if ($description === '') {
                $description = trim((string) ($meta['og_description'] ?? ''));
            }

            $html = self::renderContent((string) ($page['content'] ?? ''));
            $text = self::plainText($html);

            $checks = [];
            $penalty = 0;
            $add = static function (string $key, string $label, string $status, string $message, int $cost) use (&$checks, &$penalty): void {
                $checks[] = [
                    'key'     => $key,
                    'label'   => ModoSeo::t($label),
                    'status'  => $status,
                    'message' => $message,
                    'penalty' => $status === 'pass' ? 0 : $cost,
                ];
                if ($status !== 'pass') {
                    $penalty += $cost;
                }
            };

            // Title length.
            $titleLength = self::length($title);
            if ($title === '') {
                $add('title_length', 'label_title_length', 'issue', ModoSeo::t('c_title_missing'), 10);
            } elseif ($titleLength >= 30 && $titleLength <= 60) {
                $add('title_length', 'label_title_length', 'pass', ModoSeo::t('c_title_pass', [$titleLength]), 0);
            } elseif ($titleLength >= 20 && $titleLength <= 65) {
                $add('title_length', 'label_title_length', 'warning', ModoSeo::t('c_title_warn', [$titleLength]), 5);
            } else {
                $add('title_length', 'label_title_length', 'issue', ModoSeo::t('c_title_issue', [$titleLength]), 10);
            }

            // Meta description length.
            $descriptionLength = self::length($description);
            if ($description === '') {
                $add('description_length', 'label_description_length', 'issue', ModoSeo::t('c_desc_missing'), 10);
            } elseif ($descriptionLength >= 120 && $descriptionLength <= 160) {
                $add('description_length', 'label_description_length', 'pass', ModoSeo::t('c_desc_pass', [$descriptionLength]), 0);
            } elseif ($descriptionLength >= 80 && $descriptionLength <= 180) {
                $add('description_length', 'label_description_length', 'warning', ModoSeo::t('c_desc_warn', [$descriptionLength]), 5);
            } else {
                $add('description_length', 'label_description_length', 'issue', ModoSeo::t('c_desc_issue', [$descriptionLength]), 10);
            }

            // Focus keyword.
            $firstParagraph = '';
            if (preg_match('#<p\b[^>]*>(.*?)</p>#is', $html, $match)) {
                $firstParagraph = self::plainText((string) $match[1]);
            }
            if ($firstParagraph === '') {
                $firstParagraph = self::substr($text, 0, 320);
            }

            if ($keyword === '') {
                $add('focus_keyword', 'label_focus_keyword', 'warning', ModoSeo::t('c_kw_missing'), 4);
            } else {
                if (self::contains($title, $keyword)) {
                    $add('keyword_title', 'label_keyword_title', 'pass', ModoSeo::t('c_kw_title_pass'), 0);
                } else {
                    $add('keyword_title', 'label_keyword_title', 'issue', ModoSeo::t('c_kw_title_issue'), 8);
                }

                if ($description !== '' && self::contains($description, $keyword)) {
                    $add('keyword_description', 'label_keyword_description', 'pass', ModoSeo::t('c_kw_desc_pass'), 0);
                } else {
                    $add('keyword_description', 'label_keyword_description', 'warning', ModoSeo::t('c_kw_desc_issue'), 5);
                }

                if (self::keywordInSlug($slug, $keyword)) {
                    $add('keyword_slug', 'label_keyword_slug', 'pass', ModoSeo::t('c_kw_slug_pass'), 0);
                } else {
                    $add('keyword_slug', 'label_keyword_slug', 'warning', ModoSeo::t('c_kw_slug_issue'), 4);
                }

                if (self::contains($firstParagraph, $keyword)) {
                    $add('keyword_first_paragraph', 'label_keyword_first_paragraph', 'pass', ModoSeo::t('c_kw_first_pass'), 0);
                } else {
                    $add('keyword_first_paragraph', 'label_keyword_first_paragraph', 'warning', ModoSeo::t('c_kw_first_issue'), 4);
                }
            }

            // Word count.
            $words = self::wordCount($text);
            if ($words >= 300) {
                $add('word_count', 'label_word_count', 'pass', ModoSeo::t('c_words_pass', [$words]), 0);
            } elseif ($words >= 120) {
                $add('word_count', 'label_word_count', 'warning', ModoSeo::t('c_words_warn', [$words]), 5);
            } else {
                $add('word_count', 'label_word_count', 'issue', ModoSeo::t('c_words_issue', [$words]), 10);
            }

            // Heading structure.
            $headings = ['h1' => 0, 'h2' => 0, 'h3' => 0];
            if (preg_match_all('#<h([1-6])\b[^>]*>.*?</h\1>#is', $html, $matches)) {
                foreach ($matches[1] as $level) {
                    $key = 'h' . (int) $level;
                    if (isset($headings[$key])) {
                        $headings[$key]++;
                    }
                }
            }

            if ($headings['h1'] === 0) {
                $add('headings_h1', 'label_h1', 'pass', ModoSeo::t('c_h1_pass'), 0);
            } elseif ($headings['h1'] === 1) {
                $add('headings_h1', 'label_h1', 'warning', ModoSeo::t('c_h1_warn', [$headings['h1']]), 3);
            } else {
                $add('headings_h1', 'label_h1', 'issue', ModoSeo::t('c_h1_issue', [$headings['h1']]), 6);
            }

            if ($headings['h2'] > 0) {
                $add('headings_h2', 'label_h2', 'pass', ModoSeo::t('c_h2_pass', [$headings['h2']]), 0);
            } elseif ($words >= 300) {
                $add('headings_h2', 'label_h2', 'warning', ModoSeo::t('c_h2_warn'), 5);
            } else {
                $add('headings_h2', 'label_h2', 'pass', ModoSeo::t('c_h2_pass', [0]), 0);
            }

            if ($headings['h3'] > 0 && $headings['h2'] === 0) {
                $add('headings_h3', 'label_h3', 'warning', ModoSeo::t('c_h3_warn'), 3);
            } else {
                $add('headings_h3', 'label_h3', 'pass', ModoSeo::t('c_h3_pass'), 0);
            }

            // Links.
            $internal = 0;
            $external = 0;
            if (preg_match_all('#<a\b[^>]*href\s*=\s*(["\'])(.*?)\1#is', $html, $links)) {
                foreach ($links[2] as $href) {
                    $href = trim(html_entity_decode((string) $href, ENT_QUOTES, 'UTF-8'));
                    if ($href === '' || $href[0] === '#') {
                        continue;
                    }
                    if (preg_match('#^(mailto:|tel:|javascript:)#i', $href)) {
                        continue;
                    }
                    if (preg_match('#^(https?:)?//#i', $href)) {
                        $external++;
                    } else {
                        $internal++;
                    }
                }
            }

            if ($internal > 0) {
                $add('internal_links', 'label_internal_links', 'pass', ModoSeo::t('c_links_in_pass', [$internal]), 0);
            } else {
                $add('internal_links', 'label_internal_links', 'warning', ModoSeo::t('c_links_in_warn'), 4);
            }

            if ($external > 0) {
                $add('external_links', 'label_external_links', 'pass', ModoSeo::t('c_links_ext_pass', [$external]), 0);
            } else {
                $add('external_links', 'label_external_links', 'warning', ModoSeo::t('c_links_ext_warn'), 2);
            }

            // Images and alt text.
            $images = 0;
            $missingAlt = 0;
            if (preg_match_all('#<img\b[^>]*>#is', $html, $imgMatches)) {
                $images = count($imgMatches[0]);
                foreach ($imgMatches[0] as $imageTag) {
                    if (preg_match('#\balt\s*=\s*(["\'])(.*?)\1#is', $imageTag, $altMatch)) {
                        if (trim(html_entity_decode((string) $altMatch[2], ENT_QUOTES, 'UTF-8')) === '') {
                            $missingAlt++;
                        }
                    } else {
                        $missingAlt++;
                    }
                }
            }

            if ($images === 0) {
                $add('images_alt', 'label_images_alt', 'pass', ModoSeo::t('c_images_none'), 0);
            } elseif ($missingAlt === 0) {
                $add('images_alt', 'label_images_alt', 'pass', ModoSeo::t('c_images_pass'), 0);
            } elseif ($missingAlt <= 2) {
                $add('images_alt', 'label_images_alt', 'warning', ModoSeo::t('c_images_warn', [$missingAlt]), 4);
            } else {
                $add('images_alt', 'label_images_alt', 'issue', ModoSeo::t('c_images_issue', [$missingAlt]), 8);
            }

            // Slug length.
            $slugLength = self::length($slug);
            if ($slug === '') {
                $add('slug_length', 'label_slug_length', 'issue', ModoSeo::t('c_slug_missing'), 8);
            } elseif ($slugLength <= 60) {
                $add('slug_length', 'label_slug_length', 'pass', ModoSeo::t('c_slug_pass', [$slugLength]), 0);
            } elseif ($slugLength <= 75) {
                $add('slug_length', 'label_slug_length', 'warning', ModoSeo::t('c_slug_warn', [$slugLength]), 3);
            } else {
                $add('slug_length', 'label_slug_length', 'issue', ModoSeo::t('c_slug_issue', [$slugLength]), 6);
            }

            $score = max(0, min(100, 100 - $penalty));

            return [
                'score'  => $score,
                'checks' => $checks,
                'stats'  => [
                    'words'          => $words,
                    'h1'             => $headings['h1'],
                    'h2'             => $headings['h2'],
                    'h3'             => $headings['h3'],
                    'internal_links' => $internal,
                    'external_links' => $external,
                    'images'         => $images,
                    'missing_alt'    => $missingAlt,
                    'title_length'   => $titleLength,
                    'description_length' => $descriptionLength,
                    'slug_length'    => $slugLength,
                ],
            ];
        }

        private static function renderContent(string $content): string
        {
            $trimmed = ltrim($content);
            if ($trimmed !== '' && $trimmed[0] === '{' && class_exists('\Core\LegacyEditorContent')) {
                try {
                    return (string) \Core\LegacyEditorContent::render($content);
                } catch (\Throwable $e) {
                    // Fall back to the raw value.
                }
            }

            return $content;
        }

        private static function plainText(string $html): string
        {
            $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');

            return trim((string) preg_replace('/\s+/u', ' ', $text));
        }

        private static function contains(string $haystack, string $needle): bool
        {
            if ($haystack === '' || $needle === '') {
                return false;
            }

            if (function_exists('mb_stripos')) {
                return mb_stripos($haystack, $needle) !== false;
            }

            return stripos($haystack, $needle) !== false;
        }

        private static function keywordInSlug(string $slug, string $keyword): bool
        {
            if ($slug === '' || $keyword === '') {
                return false;
            }

            $slug = strtolower($slug);
            $keyword = strtolower($keyword);
            if (str_contains($slug, str_replace(' ', '-', $keyword))) {
                return true;
            }

            $normalized = (string) preg_replace('/[^a-z0-9]+/', '-', $keyword);
            $normalized = trim($normalized, '-');

            return $normalized !== '' && str_contains($slug, $normalized);
        }

        private static function wordCount(string $text): int
        {
            if ($text === '') {
                return 0;
            }

            if (preg_match_all("/[\p{L}\p{N}]+(?:['\x{2019}\-][\p{L}\p{N}]+)*/u", $text, $matches)) {
                return count($matches[0]);
            }

            return 0;
        }

        private static function length(string $value): int
        {
            return function_exists('mb_strlen') ? (int) mb_strlen($value) : strlen($value);
        }

        private static function substr(string $value, int $start, int $length): string
        {
            return function_exists('mb_substr') ? (string) mb_substr($value, $start, $length) : substr($value, $start, $length);
        }
    }
}

/**
 * Frontend output: verification tags, robots, Twitter Cards and JSON-LD.
 */
if (!class_exists('ModoSeo_Frontend')) {

    final class ModoSeo_Frontend
    {
        private static bool $rendered = false;

        public static function init(): void
        {
            if (!class_exists('\Core\Hooks')) {
                return;
            }

            \Core\Hooks::addAction('theme_head', [self::class, 'head']);
        }

        public static function head(): void
        {
            if (self::$rendered) {
                return;
            }
            self::$rendered = true;

            self::verificationTags();

            if (!class_exists('ThemeState')) {
                return;
            }

            $page = \ThemeState::$currentPage ?? null;
            if (!is_array($page) || empty($page['id'])) {
                return;
            }

            $meta = ModoSeo_Repo::getMeta((int) $page['id']);
            $seo = \ThemeState::$seoPayload ?? [];
            $esc = static function (string $value): string {
                return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            };

            $robots = trim((string) ($meta['robots'] ?? ''));
            if ($robots === '') {
                $robots = ModoSeo::opt('default_robots', 'index,follow');
            }
            if ($robots !== '' && $robots !== 'index,follow') {
                echo '<meta name="robots" content="' . $esc($robots) . '">' . PHP_EOL;
            }

            $title = trim((string) ($meta['og_title'] ?? ''));
            if ($title === '') {
                $title = trim((string) ($seo['title'] ?? ''));
            }
            if ($title === '') {
                $title = trim((string) ($page['meta_title'] ?? ''));
            }
            if ($title === '') {
                $title = trim((string) ($page['title'] ?? ''));
            }

            $description = trim((string) ($meta['og_description'] ?? ''));
            if ($description === '') {
                $description = trim((string) ($seo['description'] ?? ''));
            }
            if ($description === '') {
                $description = trim((string) ($page['meta_description'] ?? ''));
            }

            $image = trim((string) ($meta['og_image'] ?? ''));
            if ($image === '') {
                $image = trim((string) ($seo['og_image'] ?? ''));
            }
            if ($image === '') {
                $image = trim((string) ($page['featured_image'] ?? ''));
            }
            $image = self::absoluteUrl($image);

            $handle = self::normalizeHandle(ModoSeo::opt('twitter_handle'));

            echo '<meta name="twitter:card" content="' . $esc($image !== '' ? 'summary_large_image' : 'summary') . '">' . PHP_EOL;
            if ($title !== '') {
                echo '<meta name="twitter:title" content="' . $esc($title) . '">' . PHP_EOL;
            }
            if ($description !== '') {
                echo '<meta name="twitter:description" content="' . $esc($description) . '">' . PHP_EOL;
            }
            if ($image !== '') {
                echo '<meta name="twitter:image" content="' . $esc($image) . '">' . PHP_EOL;
            }
            if ($handle !== '') {
                echo '<meta name="twitter:site" content="' . $esc('@' . $handle) . '">' . PHP_EOL;
            }

            self::jsonLd($page, $meta, $seo, $title, $description, $image);
        }

        private static function verificationTags(): void
        {
            $google = trim(ModoSeo::opt('google_verification'));
            $bing = trim(ModoSeo::opt('bing_verification'));

            if ($google !== '') {
                echo '<meta name="google-site-verification" content="' . htmlspecialchars($google, ENT_QUOTES, 'UTF-8') . '">' . PHP_EOL;
            }
            if ($bing !== '') {
                echo '<meta name="msvalidate.01" content="' . htmlspecialchars($bing, ENT_QUOTES, 'UTF-8') . '">' . PHP_EOL;
            }
        }

        /**
         * @param array<string,mixed> $page
         * @param array<string,mixed>|null $meta
         * @param array<string,mixed> $seo
         */
        private static function jsonLd(array $page, ?array $meta, array $seo, string $title, string $description, string $image): void
        {
            $type = self::resolveSchemaType($page, $meta);

            $url = self::pageUrl($page);
            if ($url === '') {
                return;
            }

            $siteName = self::siteName();
            $language = trim((string) ($page['lang'] ?? ''));
            $author = trim((string) ($page['author_name'] ?? ''));
            if ($author === '') {
                $author = $siteName;
            }

            $primary = [
                '@type'            => $type,
                '@id'              => $url . '#primary',
                'url'              => $url,
                'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $url],
                'name'             => $title,
                'description'      => $description,
            ];
            if ($language !== '') {
                $primary['inLanguage'] = $language;
            }
            if ($image !== '') {
                $primary['image'] = $image;
            }

            if (in_array($type, ['Article', 'BlogPosting', 'NewsArticle'], true)) {
                $primary['headline'] = $title;
                $primary['author'] = ['@type' => 'Person', 'name' => $author];
                $primary['publisher'] = ['@type' => 'Organization', 'name' => $siteName];
                $published = self::isoDate($page['published_at'] ?? ($page['created_at'] ?? ''));
                $modified = self::isoDate($page['updated_at'] ?? '');
                if ($published !== '') {
                    $primary['datePublished'] = $published;
                }
                if ($modified !== '') {
                    $primary['dateModified'] = $modified;
                }
            } else {
                $primary['isPartOf'] = ['@type' => 'WebSite', 'name' => $siteName, 'url' => self::siteBase()];
            }

            $graph = [$primary];

            $json = json_encode(
                ['@context' => 'https://schema.org', '@graph' => $graph],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            if (!is_string($json)) {
                return;
            }

            echo '<script type="application/ld+json">' . str_replace('</', '<\\/', $json) . '</script>' . PHP_EOL;
        }

        /**
         * @param array<string,mixed> $page
         * @param array<string,mixed>|null $meta
         */
        private static function resolveSchemaType(array $page, ?array $meta): string
        {
            $allowed = ['Article', 'BlogPosting', 'WebPage', 'NewsArticle'];
            $type = trim((string) ($meta['schema_type'] ?? ''));

            if ($type === '' || $type === 'auto') {
                $default = trim(ModoSeo::opt('default_schema_type', 'auto'));
                $type = in_array($default, $allowed, true) ? $default : '';
            }

            if (!in_array($type, $allowed, true)) {
                $type = (($page['type'] ?? 'page') === 'post') ? 'BlogPosting' : 'WebPage';
            }

            return $type;
        }

        /** @param array<string,mixed> $page */
        private static function pageUrl(array $page): string
        {
            if (function_exists('page_url')) {
                return self::absoluteUrl((string) page_url($page, false));
            }

            $slug = trim((string) ($page['slug'] ?? ''));
            if (($page['type'] ?? 'page') === 'post') {
                return self::absoluteUrl('/' . $slug);
            }

            return self::absoluteUrl($slug === '' || $slug === 'home' ? '/' : '/' . $slug);
        }

        private static function absoluteUrl(string $url): string
        {
            $url = trim($url);
            if ($url === '') {
                return '';
            }
            if (preg_match('#^https?://#i', $url)) {
                return $url;
            }

            if (function_exists('resolve_media_url')) {
                $url = (string) resolve_media_url($url);
            }
            if (preg_match('#^https?://#i', $url)) {
                return $url;
            }

            $origin = self::siteOrigin();

            return $origin !== '' ? rtrim($origin, '/') . '/' . ltrim($url, '/') : $url;
        }

        private static function siteOrigin(): string
        {
            if (class_exists('\Core\Router') && method_exists('\Core\Router', 'getSiteOrigin')) {
                return rtrim((string) \Core\Router::getSiteOrigin(), '/');
            }

            $base = self::siteBase();
            if ($base !== '') {
                $parts = parse_url($base);
                if (!empty($parts['scheme']) && !empty($parts['host'])) {
                    return $parts['scheme'] . '://' . $parts['host']
                        . (!empty($parts['port']) ? ':' . $parts['port'] : '');
                }
            }

            return '';
        }

        private static function siteBase(): string
        {
            if (class_exists('\Core\Router')) {
                return rtrim((string) \Core\Router::getSiteUrl(), '/');
            }
            if (function_exists('site_url')) {
                return rtrim((string) site_url('', false), '/');
            }

            return '';
        }

        private static function siteName(): string
        {
            if (class_exists('\Core\Router')) {
                return trim((string) \Core\Router::getOption('site_title', 'Modo CMS'));
            }

            return 'Modo CMS';
        }

        private static function isoDate($value): string
        {
            $value = trim((string) $value);
            if ($value === '') {
                return '';
            }
            $timestamp = strtotime($value);

            return $timestamp !== false ? date('c', $timestamp) : '';
        }

        private static function normalizeHandle(string $handle): string
        {
            $handle = ltrim(trim($handle), '@');
            $handle = (string) preg_replace('/[^A-Za-z0-9_]/', '', $handle);

            return function_exists('mb_substr') ? mb_substr($handle, 0, 30) : substr($handle, 0, 30);
        }
    }
}

/**
 * Admin screens, editor panel, audit UI and dashboard widget.
 */
if (!class_exists('ModoSeo_Admin')) {

    final class ModoSeo_Admin
    {
        public static function init(): void
        {
            ModoSeo_Repo::ensureTables();
            self::handleActions();

            \Core\Hooks::addAction('admin_head', [self::class, 'headAssets']);
            \Core\Hooks::addAction('admin_dashboard_widgets', [self::class, 'dashboardWidget']);
            \Core\Hooks::addAction('admin-edit-form', [self::class, 'renderEditorPanel']);
            \Core\Hooks::addAction('admin-save-page', [self::class, 'saveEditorPanel']);
        }

        public static function render(): void
        {
            if (!class_exists('\Core\Auth')) {
                return;
            }

            ModoSeo_Repo::ensureTables();

            $tab = (string) ($_GET['mseo_tab'] ?? 'settings');
            if (!in_array($tab, ['settings', 'audit'], true)) {
                $tab = 'settings';
            }

            if ($tab === 'audit' && !\Core\Auth::can('manage_pages')) {
                self::noAccess(ModoSeo::t('no_access_audit'));
                return;
            }
            if ($tab === 'settings' && !\Core\Auth::can('manage_settings')) {
                self::noAccess(ModoSeo::t('no_access_settings'));
                return;
            }

            $e = static function (string $value): string {
                return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            };

            echo '<div class="page-header">';
            echo '<div><h1 class="page-title">' . $e(ModoSeo::t('plugin_name')) . '</h1>';
            echo '<p style="color:var(--text-muted);font-size:13px;margin:4px 0 0;">' . $e(ModoSeo::t('plugin_desc')) . '</p></div>';
            echo '</div>';

            echo '<div class="mseo-tabs">';
            $settingsClass = $tab === 'settings' ? ' active' : '';
            $auditClass = $tab === 'audit' ? ' active' : '';
            echo '<a class="mseo-tab' . $settingsClass . '" href="plugins.php?id=' . $e(ModoSeo::ID) . '&mseo_tab=settings">' . $e(ModoSeo::t('tab_settings')) . '</a>';
            echo '<a class="mseo-tab' . $auditClass . '" href="plugins.php?id=' . $e(ModoSeo::ID) . '&mseo_tab=audit">' . $e(ModoSeo::t('tab_audit')) . '</a>';
            echo '</div>';

            echo self::noticeHtml();

            if ($tab === 'audit') {
                self::renderAudit();
            } else {
                self::renderSettings();
            }
        }

        public static function headAssets(): void
        {
            $script = basename((string) ($_SERVER['PHP_SELF'] ?? ''));
            $isPlugin = $script === 'plugins.php' && (string) ($_GET['id'] ?? '') === ModoSeo::ID;
            $isEditor = $script === 'page-edit.php';
            $isDashboard = $script === 'index.php';

            if (!$isPlugin && !$isEditor && !$isDashboard) {
                return;
            }

            echo '<link rel="stylesheet" href="' . htmlspecialchars(ModoSeo::assetUrl('admin.css'), ENT_QUOTES, 'UTF-8') . '">' . PHP_EOL;
        }

        // -----------------------------------------------------------------
        // POST actions (executed before the admin header is rendered).
        // -----------------------------------------------------------------

        private static function handleActions(): void
        {
            if (!class_exists('\Core\Auth') || !\Core\Auth::check()) {
                return;
            }
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                return;
            }

            $isSettings = isset($_POST['mseo_save_settings']);
            $isScan = isset($_POST['mseo_scan']);
            if (!$isSettings && !$isScan) {
                return;
            }

            $tab = $isScan ? 'audit' : 'settings';

            if (!class_exists('\Core\Security')
                || !\Core\Security::verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
                self::redirectWithNotice($tab, 'csrf');
            }

            if ($isSettings) {
                if (!\Core\Auth::can('manage_settings')) {
                    self::redirectWithNotice($tab, 'capability');
                }
                self::saveSettings($_POST);
                ModoSeo::purgeCache();
                if (class_exists('\Core\Audit')) {
                    \Core\Audit::log('modo_seo.settings.save', ModoSeo::ID);
                }
                self::redirectWithNotice($tab, 'saved');
            }

            if (!\Core\Auth::can('manage_pages')) {
                self::redirectWithNotice($tab, 'capability');
            }
            $count = ModoSeo_Repo::scanAll(ModoSeo::auditTypes());
            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_seo.audit.scan', ModoSeo::ID, ['count' => $count]);
            }
            self::redirectWithNotice($tab, $count > 0 ? 'scanned' : 'scan_none', $count);
        }

        /** @param array<string,mixed> $post */
        private static function saveSettings(array $post): void
        {
            $robots = (string) ($post['mseo_default_robots'] ?? 'index,follow');
            if (!in_array($robots, ['index,follow', 'noindex,follow', 'index,nofollow', 'noindex,nofollow'], true)) {
                $robots = 'index,follow';
            }
            ModoSeo::setOption('default_robots', $robots);

            $handle = ltrim(trim((string) ($post['mseo_twitter_handle'] ?? '')), '@');
            $handle = (string) preg_replace('/[^A-Za-z0-9_]/', '', $handle);
            ModoSeo::setOption('twitter_handle', function_exists('mb_substr') ? mb_substr($handle, 0, 30) : substr($handle, 0, 30));

            $schema = (string) ($post['mseo_default_schema_type'] ?? 'auto');
            if (!in_array($schema, ['auto', 'Article', 'BlogPosting', 'WebPage', 'NewsArticle'], true)) {
                $schema = 'auto';
            }
            ModoSeo::setOption('default_schema_type', $schema);

            ModoSeo::setOption('google_verification', self::cleanToken((string) ($post['mseo_google_verification'] ?? '')));
            ModoSeo::setOption('bing_verification', self::cleanToken((string) ($post['mseo_bing_verification'] ?? '')));

            $auditTypes = $post['mseo_audit_types'] ?? [];
            $auditTypes = is_array($auditTypes) ? $auditTypes : [];
            $auditTypes = array_values(array_intersect(['page', 'post'], array_map('strval', $auditTypes)));
            if ($auditTypes === []) {
                $auditTypes = ['page', 'post'];
            }
            ModoSeo::setOption('audit_types', implode(',', $auditTypes));

            $good = (int) ($post['mseo_score_good'] ?? 80);
            $good = max(50, min(100, $good));
            $warn = (int) ($post['mseo_score_warn'] ?? 50);
            $warn = max(0, min(99, $warn));
            if ($warn >= $good) {
                $warn = max(0, $good - 10);
            }
            ModoSeo::setOption('score_good', (string) $good);
            ModoSeo::setOption('score_warn', (string) $warn);
        }

        private static function cleanToken(string $value): string
        {
            $value = trim(strip_tags($value));
            $value = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value);

            return function_exists('mb_substr') ? mb_substr($value, 0, 200) : substr($value, 0, 200);
        }

        private static function redirectWithNotice(string $tab, string $notice, int $count = 0): void
        {
            $query = ['id' => ModoSeo::ID, 'mseo_tab' => $tab, 'mseo_notice' => $notice];
            if ($count > 0) {
                $query['mseo_count'] = $count;
            }

            $url = ModoSeo::adminUrl('plugins.php?' . http_build_query($query));
            if (!headers_sent()) {
                header('Location: ' . $url, true, 303);
            }
            exit;
        }

        public static function noticeHtml(): string
        {
            $notice = (string) ($_GET['mseo_notice'] ?? '');
            if ($notice === '') {
                return '';
            }

            $count = (int) ($_GET['mseo_count'] ?? 0);
            $map = [
                'saved'     => ['success', ModoSeo::t('saved')],
                'scanned'   => ['success', ModoSeo::t('scan_done', [$count])],
                'scan_none' => ['warning', ModoSeo::t('scan_none')],
                'csrf'      => ['error', ModoSeo::t('csrf_error')],
                'capability' => ['error', ModoSeo::t('no_access_generic')],
            ];
            [$type, $text] = $map[$notice] ?? ['info', $notice];

            return '<div class="mseo-notice mseo-notice--' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div>';
        }

        // -----------------------------------------------------------------
        // Settings screen.
        // -----------------------------------------------------------------

        private static function renderSettings(): void
        {
            $e = static function (string $value): string {
                return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            };

            $robots = ModoSeo::opt('default_robots', 'index,follow');
            $auditTypes = ModoSeo::auditTypes();
            $schema = ModoSeo::opt('default_schema_type', 'auto');
            [$good, $warn] = ModoSeo::thresholds();
            $csrf = ModoSeo::csrf();

            echo '<form method="post" action="plugins.php?id=' . $e(ModoSeo::ID) . '&mseo_tab=settings" class="card mseo-settings">';
            echo '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '">';
            echo '<input type="hidden" name="mseo_save_settings" value="1">';

            echo '<h2 class="mseo-section-title">' . $e(ModoSeo::t('settings_general')) . '</h2>';

            echo '<div class="mseo-grid">';
            echo '<div class="form-group"><label class="form-label" for="mseo_default_robots">' . $e(ModoSeo::t('default_robots')) . '</label>';
            echo '<select class="form-control" id="mseo_default_robots" name="mseo_default_robots">';
            foreach ([
                'index,follow'    => 'robots_index_follow',
                'noindex,follow'  => 'robots_noindex_follow',
                'index,nofollow'  => 'robots_index_nofollow',
                'noindex,nofollow' => 'robots_noindex_nofollow',
            ] as $value => $labelKey) {
                echo '<option value="' . $e($value) . '"' . ($robots === $value ? ' selected' : '') . '>' . $e(ModoSeo::t($labelKey)) . '</option>';
            }
            echo '</select><small class="mseo-help">' . $e(ModoSeo::t('default_robots_help')) . '</small></div>';

            echo '<div class="form-group"><label class="form-label" for="mseo_twitter_handle">' . $e(ModoSeo::t('twitter_handle')) . '</label>';
            echo '<input class="form-control" type="text" id="mseo_twitter_handle" name="mseo_twitter_handle" value="' . $e(ModoSeo::opt('twitter_handle')) . '" placeholder="@modocms">';
            echo '<small class="mseo-help">' . $e(ModoSeo::t('twitter_handle_help')) . '</small></div>';

            echo '<div class="form-group"><label class="form-label" for="mseo_default_schema_type">' . $e(ModoSeo::t('default_schema_type')) . '</label>';
            echo '<select class="form-control" id="mseo_default_schema_type" name="mseo_default_schema_type">';
            echo '<option value="auto"' . ($schema === 'auto' ? ' selected' : '') . '>' . $e(ModoSeo::t('schema_auto')) . '</option>';
            foreach (['Article', 'BlogPosting', 'WebPage', 'NewsArticle'] as $type) {
                echo '<option value="' . $e($type) . '"' . ($schema === $type ? ' selected' : '') . '>' . $e($type) . '</option>';
            }
            echo '</select><small class="mseo-help">' . $e(ModoSeo::t('schema_help')) . '</small></div>';
            echo '</div>';

            echo '<h2 class="mseo-section-title">' . $e(ModoSeo::t('verification')) . '</h2>';
            echo '<div class="mseo-grid">';
            echo '<div class="form-group"><label class="form-label" for="mseo_google_verification">' . $e(ModoSeo::t('google_verification')) . '</label>';
            echo '<input class="form-control" type="text" id="mseo_google_verification" name="mseo_google_verification" value="' . $e(ModoSeo::opt('google_verification')) . '"></div>';
            echo '<div class="form-group"><label class="form-label" for="mseo_bing_verification">' . $e(ModoSeo::t('bing_verification')) . '</label>';
            echo '<input class="form-control" type="text" id="mseo_bing_verification" name="mseo_bing_verification" value="' . $e(ModoSeo::opt('bing_verification')) . '"></div>';
            echo '</div>';
            echo '<small class="mseo-help">' . $e(ModoSeo::t('verification_help')) . '</small>';

            echo '<h2 class="mseo-section-title">' . $e(ModoSeo::t('audit_settings')) . '</h2>';
            echo '<div class="mseo-grid">';
            echo '<div class="form-group"><span class="form-label">' . $e(ModoSeo::t('audit_types')) . '</span>';
            echo '<label class="mseo-check"><input type="checkbox" name="mseo_audit_types[]" value="page"' . (in_array('page', $auditTypes, true) ? ' checked' : '') . '> <span>' . $e(ModoSeo::t('type_page')) . '</span></label>';
            echo '<label class="mseo-check"><input type="checkbox" name="mseo_audit_types[]" value="post"' . (in_array('post', $auditTypes, true) ? ' checked' : '') . '> <span>' . $e(ModoSeo::t('type_post')) . '</span></label>';
            echo '<small class="mseo-help">' . $e(ModoSeo::t('audit_types_help')) . '</small></div>';

            echo '<div class="form-group"><span class="form-label">' . $e(ModoSeo::t('score_thresholds')) . '</span>';
            echo '<div class="mseo-thresholds">';
            echo '<label>' . $e(ModoSeo::t('score_good')) . ' <input class="form-control" type="number" min="50" max="100" name="mseo_score_good" value="' . $e((string) $good) . '"></label>';
            echo '<label>' . $e(ModoSeo::t('score_warn')) . ' <input class="form-control" type="number" min="0" max="99" name="mseo_score_warn" value="' . $e((string) $warn) . '"></label>';
            echo '</div><small class="mseo-help">' . $e(ModoSeo::t('thresholds_help')) . '</small></div>';
            echo '</div>';

            echo '<button type="submit" class="btn btn-primary">' . $e(ModoSeo::t('save_settings')) . '</button>';
            echo '</form>';
        }

        // -----------------------------------------------------------------
        // Audit screen.
        // -----------------------------------------------------------------

        private static function renderAudit(): void
        {
            $e = static function (string $value): string {
                return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            };

            $types = ModoSeo::auditTypes();
            [$good, $warn] = ModoSeo::thresholds();

            $typeFilter = (string) ($_GET['type'] ?? 'all');
            if ($typeFilter !== 'all' && !in_array($typeFilter, $types, true)) {
                $typeFilter = 'all';
            }
            $scoreFilter = (string) ($_GET['score'] ?? 'all');
            if (!in_array($scoreFilter, ['all', 'good', 'warn', 'poor', 'unscanned'], true)) {
                $scoreFilter = 'all';
            }
            $q = trim((string) ($_GET['q'] ?? ''));
            $perPage = 20;
            $pageNumber = max(1, (int) ($_GET['paged'] ?? 1));

            $total = ModoSeo_Repo::auditCount($types, $typeFilter, $scoreFilter, $q, $good, $warn);
            $totalPages = max(1, (int) ceil($total / $perPage));
            $pageNumber = min($pageNumber, $totalPages);
            $offset = ($pageNumber - 1) * $perPage;

            $rows = ModoSeo_Repo::auditList($types, $typeFilter, $scoreFilter, $q, $good, $warn, $perPage, $offset);
            $summary = ModoSeo_Repo::auditSummary($types);

            echo '<div class="mseo-audit-head">';
            echo '<div><h2 class="mseo-section-title">' . $e(ModoSeo::t('audit_title')) . '</h2>';
            echo '<p class="mseo-help">' . $e(ModoSeo::t('audit_desc')) . '</p></div>';
            echo '<form method="post" action="plugins.php?id=' . $e(ModoSeo::ID) . '&mseo_tab=audit" class="mseo-scan-form">';
            echo '<input type="hidden" name="csrf_token" value="' . $e(ModoSeo::csrf()) . '">';
            echo '<input type="hidden" name="mseo_scan" value="1">';
            echo '<button type="submit" class="btn btn-primary">' . $e(ModoSeo::t('scan_button')) . '</button>';
            echo '</form></div>';
            echo '<p class="mseo-help">' . $e(ModoSeo::t('scan_hint')) . '</p>';

            echo '<div class="mseo-stats">';
            $average = $summary['average'] !== null ? (string) (int) round($summary['average']) : '—';
            echo '<div class="mseo-stat"><span>' . $e(ModoSeo::t('average_score')) . '</span><strong>' . $e($average) . '</strong></div>';
            echo '<div class="mseo-stat"><span>' . $e(ModoSeo::t('analyzed_count')) . '</span><strong>' . $e((string) $summary['analyzed']) . '</strong></div>';
            echo '<div class="mseo-stat"><span>' . $e(ModoSeo::t('total_count')) . '</span><strong>' . $e((string) $summary['total']) . '</strong></div>';
            echo '</div>';

            echo '<form method="get" action="plugins.php" class="mseo-filters">';
            echo '<input type="hidden" name="id" value="' . $e(ModoSeo::ID) . '">';
            echo '<input type="hidden" name="mseo_tab" value="audit">';
            echo '<label>' . $e(ModoSeo::t('filter_type')) . '<select class="form-control" name="type">';
            echo '<option value="all"' . ($typeFilter === 'all' ? ' selected' : '') . '>' . $e(ModoSeo::t('filter_all')) . '</option>';
            foreach ($types as $type) {
                echo '<option value="' . $e($type) . '"' . ($typeFilter === $type ? ' selected' : '') . '>' . $e($type === 'post' ? ModoSeo::t('type_post') : ModoSeo::t('type_page')) . '</option>';
            }
            echo '</select></label>';
            echo '<label>' . $e(ModoSeo::t('filter_score')) . '<select class="form-control" name="score">';
            foreach ([
                'all'       => 'filter_all',
                'good'      => 'filter_good',
                'warn'      => 'filter_warn',
                'poor'      => 'filter_poor',
                'unscanned' => 'filter_unscanned',
            ] as $value => $labelKey) {
                echo '<option value="' . $e($value) . '"' . ($scoreFilter === $value ? ' selected' : '') . '>' . $e(ModoSeo::t($labelKey)) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="mseo-filter-q">' . $e(ModoSeo::t('search_placeholder')) . '<input class="form-control" type="search" name="q" value="' . $e($q) . '"></label>';
            echo '<button type="submit" class="btn btn-secondary">' . $e(ModoSeo::t('filter_apply')) . '</button>';
            echo '<a href="plugins.php?id=' . $e(ModoSeo::ID) . '&mseo_tab=audit" class="btn btn-secondary">' . $e(ModoSeo::t('reset')) . '</a>';
            echo '</form>';

            if ($rows === []) {
                echo '<div class="card mseo-empty">' . $e(ModoSeo::t('no_results')) . '</div>';
                return;
            }

            echo '<div class="table-container mseo-audit-table"><table class="pro-table"><thead><tr>';
            echo '<th>' . $e(ModoSeo::t('col_page')) . '</th>';
            echo '<th>' . $e(ModoSeo::t('col_type')) . '</th>';
            echo '<th>' . $e(ModoSeo::t('col_slug')) . '</th>';
            echo '<th>' . $e(ModoSeo::t('col_score')) . '</th>';
            echo '<th>' . $e(ModoSeo::t('col_analyzed')) . '</th>';
            echo '<th>' . $e(ModoSeo::t('col_details')) . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($rows as $row) {
                $pageId = (int) ($row['id'] ?? 0);
                $stored = isset($row['mseo_score']) && $row['mseo_score'] !== null ? (int) $row['mseo_score'] : null;
                $meta = [
                    'focus_keyword'  => (string) ($row['mseo_focus_keyword'] ?? ''),
                    'robots'         => (string) ($row['mseo_robots'] ?? ''),
                    'og_description' => (string) ($row['mseo_og_description'] ?? ''),
                ];
                $analysis = ModoSeo_Analyzer::analyze($row, $meta);
                $live = self::groupChecks($analysis['checks']);
                $title = trim((string) ($row['title'] ?? ''));
                $slug = trim((string) ($row['slug'] ?? ''));
                $type = (string) ($row['type'] ?? 'page');

                echo '<tr>';
                echo '<td><a href="page-edit.php?id=' . $pageId . '">' . $e($title !== '' ? $title : ('#' . $pageId)) . '</a>';
                if ((string) ($row['status'] ?? '') !== 'published') {
                    echo ' <span class="mseo-badge mseo-badge--muted">' . $e((string) $row['status']) . '</span>';
                }
                echo '</td>';
                echo '<td>' . $e($type === 'post' ? ModoSeo::t('type_post') : ModoSeo::t('type_page')) . '</td>';
                echo '<td><code>' . $e($slug) . '</code></td>';
                echo '<td>' . self::scoreBadge($stored) . '</td>';
                echo '<td>' . $e($stored !== null ? (string) $row['mseo_analyzed_at'] : '—') . '</td>';
                echo '<td><details class="mseo-details"><summary>' . $e(ModoSeo::t('details')) . '</summary>';
                echo '<div class="mseo-details-body">';
                echo '<div class="mseo-live-score">' . $e(ModoSeo::t('score_label')) . ': <strong>' . (int) $analysis['score'] . '</strong></div>';
                foreach ([
                    'pass'    => 'checks_pass',
                    'warning' => 'checks_warning',
                    'issue'   => 'checks_issue',
                ] as $status => $labelKey) {
                    $list = $live[$status] ?? [];
                    echo '<div class="mseo-check-group mseo-check-group--' . $e($status) . '">';
                    echo '<strong>' . $e(ModoSeo::t($labelKey)) . ' (' . count($list) . ')</strong>';
                    if ($list !== []) {
                        echo '<ul>';
                        foreach ($list as $check) {
                            echo '<li><span class="mseo-check-label">' . $e((string) $check['label']) . ':</span> ' . $e((string) $check['message']) . '</li>';
                        }
                        echo '</ul>';
                    }
                    echo '</div>';
                }
                echo '</div></details></td>';
                echo '</tr>';
            }

            echo '</tbody></table></div>';

            if ($totalPages > 1) {
                $baseQuery = [
                    'id'    => ModoSeo::ID,
                    'mseo_tab' => 'audit',
                    'type'  => $typeFilter,
                    'score' => $scoreFilter,
                    'q'     => $q,
                ];
                echo '<nav class="mseo-pagination">';
                if ($pageNumber > 1) {
                    $prev = $baseQuery + ['paged' => $pageNumber - 1];
                    echo '<a class="btn btn-secondary" href="plugins.php?' . $e(http_build_query($prev)) . '">&larr; ' . $e(ModoSeo::t('pagination_prev')) . '</a>';
                }
                echo '<span>' . $e(ModoSeo::t('page_of', [$pageNumber, $totalPages])) . '</span>';
                if ($pageNumber < $totalPages) {
                    $next = $baseQuery + ['paged' => $pageNumber + 1];
                    echo '<a class="btn btn-secondary" href="plugins.php?' . $e(http_build_query($next)) . '">' . $e(ModoSeo::t('pagination_next')) . ' &rarr;</a>';
                }
                echo '</nav>';
            }
        }

        /** @param array<int,array<string,mixed>> $checks */
        private static function groupChecks(array $checks): array
        {
            $groups = ['pass' => [], 'warning' => [], 'issue' => []];

            foreach ($checks as $check) {
                $status = (string) ($check['status'] ?? 'pass');
                if (!isset($groups[$status])) {
                    $status = 'pass';
                }
                $groups[$status][] = $check;
            }

            return $groups;
        }

        private static function scoreBadge(?int $score): string
        {
            if ($score === null) {
                return '<span class="mseo-badge mseo-badge--muted">' . htmlspecialchars(ModoSeo::t('not_scanned'), ENT_QUOTES, 'UTF-8') . '</span>';
            }

            [$good, $warn] = ModoSeo::thresholds();
            if ($score >= $good) {
                $class = 'good';
            } elseif ($score >= $warn) {
                $class = 'warn';
            } else {
                $class = 'poor';
            }

            return '<span class="mseo-badge mseo-badge--' . $class . '">' . $score . '</span>';
        }

        // -----------------------------------------------------------------
        // Page editor panel.
        // -----------------------------------------------------------------

        public static function renderEditorPanel($pageId = 0): void
        {
            if (basename((string) ($_SERVER['PHP_SELF'] ?? '')) !== 'page-edit.php') {
                return;
            }
            if (!class_exists('\Core\Auth') || !\Core\Auth::can('manage_pages')) {
                return;
            }

            ModoSeo_Repo::ensureTables();
            $pageId = (int) $pageId;
            $meta = $pageId > 0 ? ModoSeo_Repo::getMeta($pageId) : null;
            $defaultRobots = ModoSeo::opt('default_robots', 'index,follow');
            $robots = trim((string) ($meta['robots'] ?? ''));
            if ($robots === '') {
                $robots = $defaultRobots;
            }
            $robotsParts = array_map('trim', explode(',', strtolower($robots)));
            $isIndex = !in_array('noindex', $robotsParts, true);
            $isFollow = !in_array('nofollow', $robotsParts, true);

            $schema = trim((string) ($meta['schema_type'] ?? 'auto'));
            if ($schema === '') {
                $schema = 'auto';
            }
            $score = isset($meta['score']) && $meta['score'] !== null && $meta['score'] !== '' ? (int) $meta['score'] : null;
            $analyzedAt = trim((string) ($meta['analyzed_at'] ?? ''));

            $e = static function (string $value): string {
                return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            };

            echo '<div class="card mseo-editor-panel">';
            echo '<input type="hidden" name="mseo_present" value="1">';
            echo '<div class="mseo-editor-panel__head">';
            echo '<h2 class="mseo-editor-panel__title">' . $e(ModoSeo::t('editor_title')) . '</h2>';
            if ($score !== null) {
                echo '<span class="mseo-editor-panel__score">' . $e(ModoSeo::t('score_label')) . ': ' . self::scoreBadge($score) . '</span>';
            }
            echo '</div>';
            echo '<p class="mseo-help">' . $e(ModoSeo::t('editor_desc')) . '</p>';

            echo '<div class="form-group"><label class="form-label" for="mseo_focus_keyword">' . $e(ModoSeo::t('focus_keyword')) . '</label>';
            echo '<input class="form-control" type="text" id="mseo_focus_keyword" name="mseo_focus_keyword" value="' . $e((string) ($meta['focus_keyword'] ?? '')) . '">';
            echo '<small class="mseo-help">' . $e(ModoSeo::t('focus_keyword_help')) . '</small></div>';

            echo '<div class="form-group"><span class="form-label">' . $e(ModoSeo::t('robots')) . '</span>';
            echo '<label class="mseo-check"><input type="checkbox" name="mseo_robots_index" value="1"' . ($isIndex ? ' checked' : '') . '> <span>' . $e(ModoSeo::t('robots_index')) . '</span></label>';
            echo '<label class="mseo-check"><input type="checkbox" name="mseo_robots_follow" value="1"' . ($isFollow ? ' checked' : '') . '> <span>' . $e(ModoSeo::t('robots_follow')) . '</span></label>';
            echo '<small class="mseo-help">' . $e(ModoSeo::t('robots_help')) . '</small></div>';

            echo '<div class="form-group"><label class="form-label" for="mseo_schema_type">' . $e(ModoSeo::t('schema_type')) . '</label>';
            echo '<select class="form-control" id="mseo_schema_type" name="mseo_schema_type">';
            echo '<option value="auto"' . ($schema === 'auto' ? ' selected' : '') . '>' . $e(ModoSeo::t('schema_auto')) . '</option>';
            foreach (['Article', 'BlogPosting', 'WebPage', 'NewsArticle'] as $type) {
                echo '<option value="' . $e($type) . '"' . ($schema === $type ? ' selected' : '') . '>' . $e($type) . '</option>';
            }
            echo '</select></div>';

            echo '<div class="form-group"><label class="form-label" for="mseo_og_title">' . $e(ModoSeo::t('og_title')) . '</label>';
            echo '<input class="form-control" type="text" id="mseo_og_title" name="mseo_og_title" value="' . $e((string) ($meta['og_title'] ?? '')) . '"></div>';

            echo '<div class="form-group"><label class="form-label" for="mseo_og_description">' . $e(ModoSeo::t('og_description')) . '</label>';
            echo '<textarea class="form-control" id="mseo_og_description" name="mseo_og_description" rows="3">' . $e((string) ($meta['og_description'] ?? '')) . '</textarea></div>';

            echo '<div class="form-group"><label class="form-label" for="mseo_og_image">' . $e(ModoSeo::t('og_image')) . '</label>';
            echo '<input class="form-control" type="text" id="mseo_og_image" name="mseo_og_image" value="' . $e((string) ($meta['og_image'] ?? '')) . '" placeholder="https://example.com/image.jpg"></div>';

            echo '<p class="mseo-help">' . $e(ModoSeo::t('og_help')) . '</p>';

            if ($analyzedAt !== '') {
                echo '<p class="mseo-help">' . $e(ModoSeo::t('analyzed_at')) . ': ' . $e($analyzedAt) . '</p>';
            }
            if (\Core\Auth::can('manage_settings')) {
                echo '<a class="mseo-link" href="plugins.php?id=' . $e(ModoSeo::ID) . '&mseo_tab=audit">' . $e(ModoSeo::t('open_audit')) . ' &rarr;</a>';
            }
            echo '</div>';
        }

        public static function saveEditorPanel($pageId = 0): void
        {
            $pageId = (int) $pageId;
            if ($pageId <= 0
                || basename((string) ($_SERVER['PHP_SELF'] ?? '')) !== 'page-edit.php'
                || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
                || !isset($_POST['mseo_present'])) {
                return;
            }
            if (!class_exists('\Core\Auth') || !\Core\Auth::can('manage_pages')) {
                return;
            }
            if (!class_exists('\Core\Security')
                || !\Core\Security::verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
                return;
            }

            $index = isset($_POST['mseo_robots_index']) ? 'index' : 'noindex';
            $follow = isset($_POST['mseo_robots_follow']) ? 'follow' : 'nofollow';

            $schema = (string) ($_POST['mseo_schema_type'] ?? 'auto');
            if (!in_array($schema, ['auto', 'Article', 'BlogPosting', 'WebPage', 'NewsArticle'], true)) {
                $schema = 'auto';
            }

            $click = static function (array $post, string $key, int $max): string {
                $value = trim(strip_tags((string) ($post[$key] ?? '')));
                $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

                return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
            };

            $ogImage = trim((string) ($_POST['mseo_og_image'] ?? ''));
            $ogImage = strip_tags($ogImage);
            $ogImage = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $ogImage);
            $validImage = preg_match('#^https?://#i', $ogImage)
                || preg_match('#^/(?!/)#', $ogImage)
                || preg_match('#^uploads/#i', $ogImage);
            if ($ogImage !== '' && !$validImage) {
                $ogImage = '';
            }
            if (function_exists('mb_substr')) {
                $ogImage = mb_substr($ogImage, 0, 500);
            } else {
                $ogImage = substr($ogImage, 0, 500);
            }

            ModoSeo_Repo::saveMeta($pageId, [
                'focus_keyword'  => $click($_POST, 'mseo_focus_keyword', 120),
                'robots'         => $index . ',' . $follow,
                'og_title'       => $click($_POST, 'mseo_og_title', 200),
                'og_description' => $click($_POST, 'mseo_og_description', 500),
                'og_image'       => $ogImage,
                'schema_type'    => $schema,
            ]);

            ModoSeo::purgeCache();

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_seo.meta.save', 'page:' . $pageId);
            }
        }

        // -----------------------------------------------------------------
        // Dashboard widget.
        // -----------------------------------------------------------------

        public static function dashboardWidget(): void
        {
            if (!class_exists('\Core\Auth') || !\Core\Auth::can('manage_pages')) {
                return;
            }

            ModoSeo_Repo::ensureTables();
            $types = ModoSeo::auditTypes();
            $summary = ModoSeo_Repo::auditSummary($types);
            $weakest = ModoSeo_Repo::weakest($types, 3);
            $e = static function (string $value): string {
                return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            };

            echo '<div class="card mseo-dashboard">';
            echo '<div class="mseo-dashboard__head">';
            echo '<h3>' . $e(ModoSeo::t('dashboard_title')) . '</h3>';
            if (\Core\Auth::can('manage_settings')) {
                echo '<a class="mseo-link" href="plugins.php?id=' . $e(ModoSeo::ID) . '&mseo_tab=audit">' . $e(ModoSeo::t('dashboard_scan_link')) . ' &rarr;</a>';
            }
            echo '</div>';

            if ($summary['average'] === null) {
                echo '<p class="mseo-help">' . $e(ModoSeo::t('dashboard_no_data')) . '</p>';
                echo '</div>';
                return;
            }

            echo '<div class="mseo-dashboard__avg">' . $e((string) (int) round($summary['average'])) . '<small>/100</small></div>';
            echo '<p class="mseo-help">' . $e(ModoSeo::t('dashboard_average')) . ' · ' . $e((string) $summary['analyzed']) . '/' . $e((string) $summary['total']) . '</p>';

            if ($weakest !== []) {
                echo '<strong class="mseo-dashboard__label">' . $e(ModoSeo::t('dashboard_weakest')) . '</strong>';
                echo '<ul class="mseo-dashboard__list">';
                foreach ($weakest as $row) {
                    $score = (int) ($row['score'] ?? 0);
                    echo '<li><a href="page-edit.php?id=' . (int) $row['id'] . '">' . $e((string) ($row['title'] ?? '')) . '</a> ' . self::scoreBadge($score) . '</li>';
                }
                echo '</ul>';
            }

            echo '</div>';
        }

        private static function noAccess(string $message): void
        {
            echo '<div class="card"><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></div>';
        }
    }
}

/**
 * Main plugin controller.
 */
if (!class_exists('ModoSeo')) {

    final class ModoSeo
    {
        public const ID = 'modo-seo';
        public const VERSION = '1.0.0';
        public const PREFIX = 'mseo_';
        public const TABLE = 'modo_seo_meta';
        public const SCHEMA_VERSION = '1';
        public const REPO_URL = 'https://github.com/ModoCMS-Plugins/plugin-modo-seo';
        public const DONATE_URL = 'https://ko-fi.com/multicolorplugins';

        /** @var array<string,string> */
        private static array $defaults = [
            'default_robots'      => 'index,follow',
            'twitter_handle'      => '',
            'default_schema_type' => 'auto',
            'google_verification' => '',
            'bing_verification'   => '',
            'audit_types'         => 'page,post',
            'score_good'          => '80',
            'score_warn'          => '50',
            'schema_version'      => '0',
            'asset_version'       => '',
        ];

        /** @var array<string,string>|null */
        private static ?array $settingsCache = null;

        private static bool $booted = false;

        public static function init(): void
        {
            if (self::$booted) {
                return;
            }
            self::$booted = true;

            self::register();

            if (class_exists('\Core\Hooks')) {
                // The table is created after all active plugins have been loaded.
                \Core\Hooks::addAction('plugins_loaded', [ModoSeo_Repo::class, 'ensureTables']);
            }

            if (defined('IN_ADMIN') && IN_ADMIN === true) {
                ModoSeo_Admin::init();
            } else {
                ModoSeo_Frontend::init();
            }

            self::maybeUpgrade();
        }

        private static function register(): void
        {
            if (function_exists('register_plugin')) {
                register_plugin(
                    self::ID,
                    'Modo SEO',
                    self::VERSION,
                    'multicolor-rgb',
                    self::DONATE_URL,
                    self::t('plugin_desc'),
                    'settings',
                    'ModoSeo::renderAdmin'
                );
            }

            if (defined('IN_ADMIN') && IN_ADMIN === true
                && function_exists('createSideMenu')
                && class_exists('\Core\Auth')
                && \Core\Auth::can('manage_settings')) {
                createSideMenu(
                    self::ID,
                    self::t('menu'),
                    self::ID,
                    '<svg class="nav-icon" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M11 19a8 8 0 100-16 8 8 0 000 16zm0-11v4m0 4h.01"/></svg>'
                );
            }
        }

        /** Entry point used by register_plugin(). */
        public static function renderAdmin(): void
        {
            ModoSeo_Admin::render();
        }

        // -----------------------------------------------------------------
        // Settings (one query, cached for the request).
        // -----------------------------------------------------------------

        /** @return array<string,string> */
        public static function settings(): array
        {
            if (self::$settingsCache !== null) {
                return self::$settingsCache;
            }

            $settings = self::$defaults;
            if (!class_exists('\Core\Database')) {
                self::$settingsCache = $settings;
                return $settings;
            }

            try {
                $db = \Core\Database::getConnection();
                $rows = $db->query("SELECT key, value FROM settings WHERE key GLOB '" . self::PREFIX . "*'")->fetchAll() ?: [];
                foreach ($rows as $row) {
                    $key = (string) ($row['key'] ?? '');
                    if (str_starts_with($key, self::PREFIX)) {
                        $name = substr($key, strlen(self::PREFIX));
                        if ($name !== '') {
                            $settings[$name] = (string) ($row['value'] ?? '');
                        }
                    }
                }
            } catch (\Throwable $e) {
                self::log($e, 'Modo SEO: settings read failed');
            }

            self::$settingsCache = $settings;

            return $settings;
        }

        public static function clearSettingsCache(): void
        {
            self::$settingsCache = null;
        }

        public static function opt(string $key, ?string $default = null): string
        {
            $settings = self::settings();
            if (array_key_exists($key, $settings)) {
                return (string) $settings[$key];
            }

            return (string) ($default ?? self::$defaults[$key] ?? '');
        }

        public static function int(string $key, ?int $default = null): int
        {
            $fallback = $default !== null ? (string) $default : (self::$defaults[$key] ?? '0');

            return (int) self::opt($key, $fallback);
        }

        public static function setOption(string $key, string $value): void
        {
            if (!class_exists('\Core\Database')) {
                return;
            }

            try {
                $db = \Core\Database::getConnection();
                $stmt = $db->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES (:k, :v)");
                $stmt->execute([':k' => self::PREFIX . $key, ':v' => $value]);
                self::$settingsCache = null;
            } catch (\Throwable $e) {
                self::log($e, 'Modo SEO: settings write failed');
            }
        }

        /** @return array<int,string> */
        public static function auditTypes(): array
        {
            $raw = self::opt('audit_types', 'page,post');
            $types = array_values(array_intersect(['page', 'post'], array_map('trim', explode(',', $raw))));

            return $types !== [] ? $types : ['page', 'post'];
        }

        /** @return array{0:int,1:int} */
        public static function thresholds(): array
        {
            $good = max(1, min(100, self::int('score_good', 80)));
            $warn = max(0, min(99, self::int('score_warn', 50)));
            if ($warn >= $good) {
                $warn = max(0, $good - 10);
            }

            return [$good, $warn];
        }

        private static function maybeUpgrade(): void
        {
            if (self::opt('asset_version') !== self::VERSION) {
                self::purgeCache();
                self::setOption('asset_version', self::VERSION);
            }
        }

        // -----------------------------------------------------------------
        // URLs, security and helpers.
        // -----------------------------------------------------------------

        public static function assetUrl(string $file): string
        {
            $base = class_exists('\Core\Router') ? rtrim((string) \Core\Router::getBaseSubdirectory(), '/') : '';

            return $base . '/plugins/' . self::ID . '/assets/' . ltrim($file, '/')
                . '?v=' . rawurlencode(self::VERSION);
        }

        public static function adminUrl(string $path = ''): string
        {
            $base = class_exists('\Core\Router') ? rtrim((string) \Core\Router::getBaseSubdirectory(), '/') : '';
            $path = ltrim($path, '/');

            return $base . '/admin' . ($path !== '' ? '/' . $path : '');
        }

        public static function csrf(): string
        {
            return class_exists('\Core\Security') ? \Core\Security::generateCsrfToken() : '';
        }

        public static function purgeCache(): void
        {
            if (class_exists('\Core\PageCache')) {
                try {
                    \Core\PageCache::purge();
                } catch (\Throwable $e) {
                    // Cache invalidation is best-effort.
                }
            }
        }

        public static function t(string $key, array $args = []): string
        {
            return ModoSeo_I18n::t($key, $args);
        }

        public static function e(string $key, array $args = []): void
        {
            ModoSeo_I18n::e($key, $args);
        }

        public static function log(\Throwable $e, string $context = ''): void
        {
            if (class_exists('\Core\Logger')) {
                try {
                    \Core\Logger::exception($e, $context !== '' ? $context : 'Modo SEO error');
                    return;
                } catch (\Throwable $ignored) {
                    // Fall through to error_log.
                }
            }

            error_log('[Modo SEO] ' . ($context !== '' ? $context . ': ' : '') . $e->getMessage());
        }
    }
}

if (class_exists('ModoSeo')) {
    ModoSeo::init();
}
