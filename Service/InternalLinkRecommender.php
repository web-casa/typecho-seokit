<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Db;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Zero-dependency local internal link recommender and per-post inbound/outbound link inspector.
 */
final class InternalLinkRecommender
{
    /**
     * Recommend top related public posts/pages for the editor's current draft or published post.
     *
     * @param array<string, mixed> $context Keys: cid, title, text, focus_kw
     * @return array<int, array{cid: int, title: string, url: string, anchor: string, score: int, incoming_links: int, is_cornerstone: int, reasons: array<int, string>}>
     */
    public static function recommend(Db $db, Options $options, array $context, int $limit = 5, ?int $now = null): array
    {
        $now = $now ?? time();
        $limit = max(1, min(15, $limit));
        $currentCid = isset($context['cid']) ? (int) $context['cid'] : 0;
        $currentTitle = TextHelper::strtolower(TextHelper::collapseWhitespace((string) ($context['title'] ?? '')));
        $currentFocus = TextHelper::strtolower(TextHelper::collapseWhitespace((string) ($context['focus_kw'] ?? '')));
        $rawText = (string) ($context['text'] ?? '');
        $plainLower = TextHelper::strtolower(TextHelper::markdownToPlainText($rawText));

        $resolver = new TrustedUrlResolver($db, $options);
        $alreadyLinkedPaths = array_keys(LinkGraphService::extractInternalLinks($rawText, $resolver));
        $alreadyLinkedMap = array_fill_keys($alreadyLinkedPaths, true);

        // Current post's categories and tags (if saved)
        $currentCats = [];
        $currentTags = [];
        if ($currentCid > 0) {
            $curRels = $db->fetchAll(
                $db
                    ->select('r.mid', 'm.type')
                    ->from('table.relationships AS r')
                    ->join('table.metas AS m', 'm.mid = r.mid')
                    ->where('r.cid = ?', $currentCid)
            );
            foreach ($curRels as $rel) {
                if (!is_array($rel) || !isset($rel['mid'], $rel['type'])) {
                    continue;
                }
                if ((string) $rel['type'] === 'category') {
                    $currentCats[(int) $rel['mid']] = true;
                } elseif ((string) $rel['type'] === 'tag') {
                    $currentTags[(int) $rel['mid']] = true;
                }
            }
        }

        $currentTokens = self::extractTokens($currentTitle . ' ' . $currentFocus);

        // Multi-bucket candidate CID recall (never selects table.contents.text):
        // Each bucket enforces strict public filters and has an independent quota (max 1050 CIDs total)
        // so private/draft rows or high-cardinality buckets never starve other buckets or the 500-post recent fallback.
        $pool = [];
        $addPoolCid = static function (int $cid) use (&$pool, $currentCid): void {
            if ($cid > 0 && $cid !== $currentCid) {
                $pool[$cid] = $cid;
            }
        };

        // Bucket 1a: public cornerstone articles (prioritizing low incoming links & oldest first)
        try {
            $cornerQ = $db
                ->select('m.object_id')
                ->from('table.' . DatabaseMigrator::TABLE_META . ' AS m')
                ->join('table.contents AS c', 'c.cid = m.object_id AND c.type = m.object_type', Db::INNER_JOIN)
                ->where('m.object_type IN ?', ['post', 'page'])
                ->where('m.is_cornerstone = ?', 1)
                ->where('c.type IN ?', ['post', 'page'])
                ->where('c.status = ?', 'publish')
                ->where('c.created <= ?', $now)
                ->where("(c.password IS NULL OR c.password = '')");
            if ($currentCid > 0) {
                $cornerQ->where('m.object_id <> ?', $currentCid);
            }
            $cornerRows = $db->fetchAll(
                $cornerQ->order('m.incoming_links', Db::SORT_ASC)->order('m.object_id', Db::SORT_ASC)->limit(150)
            );
            foreach ($cornerRows as $cr) {
                if (is_array($cr) && isset($cr['object_id'])) {
                    $addPoolCid((int) $cr['object_id']);
                }
            }
        } catch (Throwable $e) {
            DiagnosticLogger::record('link_rec_cornerstone', $e->getMessage(), $currentCid);
        }

        // Bucket 1b: literal-fragment LIKE recall across focus_kw and titles (no ESCAPE keyword)
        $needles = [];
        $rawCandidates = array_merge([$currentFocus], array_slice($currentTokens, 0, 3));
        foreach ($rawCandidates as $cand) {
            $norm = TextHelper::strtolower(TextHelper::collapseWhitespace($cand));
            $bestFrag = $norm;
            if (strpbrk($norm, '%_\\') !== false) {
                $bestFrag = '';
                $parts = preg_split('/[%_\\\\]+/', $norm);
                if (is_array($parts)) {
                    foreach ($parts as $part) {
                        if (TextHelper::strlen($part) > TextHelper::strlen($bestFrag)) {
                            $bestFrag = $part;
                        }
                    }
                }
            }
            if ($bestFrag !== '' && TextHelper::strlen($bestFrag) >= 2 && !isset($needles[$bestFrag])) {
                $needles[$bestFrag] = '%' . $bestFrag . '%';
                if (count($needles) >= 4) {
                    break;
                }
            }
        }
        if ($needles !== []) {
            $likeValues = array_values($needles);
            try {
                $kwCond = implode(' OR ', array_fill(0, count($likeValues), 'LOWER(m.focus_kw) LIKE ?'));
                $kwQ = $db
                    ->select('m.object_id')
                    ->from('table.' . DatabaseMigrator::TABLE_META . ' AS m')
                    ->join('table.contents AS c', 'c.cid = m.object_id AND c.type = m.object_type', Db::INNER_JOIN)
                    ->where('m.object_type IN ?', ['post', 'page'])
                    ->where('c.type IN ?', ['post', 'page'])
                    ->where('c.status = ?', 'publish')
                    ->where('c.created <= ?', $now)
                    ->where("(c.password IS NULL OR c.password = '')");
                if ($currentCid > 0) {
                    $kwQ->where('m.object_id <> ?', $currentCid);
                }
                $kwArgs = array_merge(['(' . $kwCond . ')'], $likeValues);
                $kwQ->where(...$kwArgs);
                $kwRows = $db->fetchAll($kwQ->order('m.incoming_links', Db::SORT_ASC)->limit(100));
                foreach ($kwRows as $kr) {
                    if (is_array($kr) && isset($kr['object_id'])) {
                        $addPoolCid((int) $kr['object_id']);
                    }
                }
            } catch (Throwable $e) {
                DiagnosticLogger::record('link_rec_kw', $e->getMessage(), $currentCid);
            }

            try {
                $titleCond = implode(' OR ', array_fill(0, count($likeValues), 'LOWER(title) LIKE ?'));
                $tQ = $db
                    ->select('cid')
                    ->from('table.contents')
                    ->where('type IN ?', ['post', 'page'])
                    ->where('status = ?', 'publish')
                    ->where('created <= ?', $now)
                    ->where("(password IS NULL OR password = '')");
                if ($currentCid > 0) {
                    $tQ->where('cid <> ?', $currentCid);
                }
                $tArgs = array_merge(['(' . $titleCond . ')'], $likeValues);
                $tQ->where(...$tArgs);
                $tRows = $db->fetchAll($tQ->order('modified', Db::SORT_DESC)->limit(100));
                foreach ($tRows as $tr) {
                    if (is_array($tr) && isset($tr['cid'])) {
                        $addPoolCid((int) $tr['cid']);
                    }
                }
            } catch (Throwable $e) {
                DiagnosticLogger::record('link_rec_title', $e->getMessage(), $currentCid);
            }
        }

        // Bucket 2: shared category or tag relationships (deduplicated & public-filtered before LIMIT)
        $midPool = array_values(array_unique(array_merge(array_keys($currentCats), array_keys($currentTags))));
        if ($midPool !== []) {
            $relQ = $db
                ->select('r.cid')
                ->from('table.relationships AS r')
                ->join('table.contents AS c', 'c.cid = r.cid', Db::INNER_JOIN)
                ->where('r.mid IN ?', $midPool)
                ->where('c.type IN ?', ['post', 'page'])
                ->where('c.status = ?', 'publish')
                ->where('c.created <= ?', $now)
                ->where("(c.password IS NULL OR c.password = '')");
            if ($currentCid > 0) {
                $relQ->where('r.cid <> ?', $currentCid);
            }
            $relCandRows = $db->fetchAll($relQ->group('r.cid')->order('r.cid', Db::SORT_DESC)->limit(200));
            foreach ($relCandRows as $rc) {
                if (is_array($rc) && isset($rc['cid'])) {
                    $addPoolCid((int) $rc['cid']);
                }
            }
        }

        // Bucket 3: recent public posts (retains full 500-post fallback for body-only keyword matches)
        $recentQ = $db
            ->select('cid')
            ->from('table.contents')
            ->where('type IN ?', ['post', 'page'])
            ->where('status = ?', 'publish')
            ->where('created <= ?', $now)
            ->where("(password IS NULL OR password = '')");
        if ($currentCid > 0) {
            $recentQ->where('cid <> ?', $currentCid);
        }
        $recentRows = $db->fetchAll($recentQ->order('modified', Db::SORT_DESC)->limit(500));
        foreach ($recentRows as $rr) {
            if (is_array($rr) && isset($rr['cid'])) {
                $addPoolCid((int) $rr['cid']);
            }
        }

        $poolCids = array_values($pool);
        if ($poolCids === []) {
            return [];
        }

        // Re-verify strict public visibility on every candidate CID (drops drafts/private/future/password rows).
        $rows = [];
        foreach (array_chunk($poolCids, 500) as $chunk) {
            $fetched = $db->fetchAll(
                $db
                    ->select('cid', 'title', 'slug', 'created', 'type', 'status', 'password')
                    ->from('table.contents')
                    ->where('type IN ?', ['post', 'page'])
                    ->where('status = ?', 'publish')
                    ->where('created <= ?', $now)
                    ->where("(password IS NULL OR password = '')")
                    ->where('cid IN ?', $chunk)
            );
            foreach ($fetched as $fRow) {
                if (is_array($fRow)) {
                    $rows[] = $fRow;
                }
            }
        }
        if ($rows === []) {
            return [];
        }

        $candCids = [];
        $postIds = [];
        $pageIds = [];
        foreach ($rows as $row) {
            if (!isset($row['cid'])) {
                continue;
            }
            $cid = (int) $row['cid'];
            if ($cid === $currentCid) {
                continue;
            }
            $candCids[] = $cid;
            if ((string) $row['type'] === 'page') {
                $pageIds[] = $cid;
            } else {
                $postIds[] = $cid;
            }
        }
        if ($candCids === []) {
            return [];
        }

        $postMetas = MetaRepository::findOrSeedManyByIds($db, 'post', $postIds);
        $pageMetas = MetaRepository::findOrSeedManyByIds($db, 'page', $pageIds);
        $candFields = MetaRepository::loadContentFieldsMap($db, $candCids);

        $candCats = [];
        $candTags = [];
        foreach (array_chunk($candCids, 500) as $chunk) {
            $relRows = $db->fetchAll(
                $db
                    ->select('r.cid', 'r.mid', 'm.type')
                    ->from('table.relationships AS r')
                    ->join('table.metas AS m', 'm.mid = r.mid')
                    ->where('r.cid IN ?', $chunk)
            );
            foreach ($relRows as $rel) {
                if (!is_array($rel) || !isset($rel['cid'], $rel['mid'], $rel['type'])) {
                    continue;
                }
                $c = (int) $rel['cid'];
                $m = (int) $rel['mid'];
                if ((string) $rel['type'] === 'category') {
                    $candCats[$c][] = $m;
                } elseif ((string) $rel['type'] === 'tag') {
                    $candTags[$c][] = $m;
                }
            }
        }

        $results = [];

        foreach ($rows as $row) {
            if (!isset($row['cid'])) {
                continue;
            }
            $cid = (int) $row['cid'];
            if ($cid === $currentCid) {
                continue;
            }
            $type = (string) $row['type'];
            $meta = $type === 'page' ? $pageMetas[$cid] ?? [] : $postMetas[$cid] ?? [];
            $metaNoindex = (int) ($meta['robots_noindex'] ?? 0);
            if (
                $metaNoindex === 1
                || $metaNoindex === 0 && EligibilityPolicy::fieldsIndicateNoindex($candFields[$cid] ?? [])
            ) {
                continue;
            }
            $catMids = $candCats[$cid] ?? [];
            $url = $resolver->contentUrl($row, $catMids) ?? '';
            if ($url === '') {
                continue;
            }
            $localPath = $resolver->toLocalPath($url) ?? '';
            if ($localPath !== '' && isset($alreadyLinkedMap[$localPath])) {
                continue;
            }

            $candTitle = TextHelper::trim((string) ($row['title'] ?? ''));
            $candTitleLower = TextHelper::strtolower($candTitle);
            $candKw = TextHelper::strtolower(TextHelper::trim((string) ($meta['focus_kw'] ?? '')));
            $isCornerstone = (int) ($meta['is_cornerstone'] ?? 0) === 1 ? 1 : 0;
            $inLinks = (int) ($meta['incoming_links'] ?? 0);

            $semanticScore = 0;
            $reasons = [];
            $suggestedAnchor = '';

            if ($candKw !== '' && $plainLower !== '' && strpos($plainLower, $candKw) !== false) {
                $semanticScore += 38;
                $reasons[] = '正文命中目标焦点词';
                $suggestedAnchor = (string) ($meta['focus_kw'] ?? '');
            } elseif (
                $candKw !== ''
                && $currentFocus !== ''
                && (
                    $candKw === $currentFocus
                    || strpos($candKw, $currentFocus) !== false
                    || strpos($currentFocus, $candKw) !== false
                )
            ) {
                $semanticScore += 24;
                $reasons[] = '焦点词主题高度相关';
            }

            if ($currentFocus !== '' && strpos($candTitleLower, $currentFocus) !== false) {
                $semanticScore += 25;
                $reasons[] = '目标标题包含本文焦点词';
            }

            // Category overlap
            foreach ($catMids as $mid) {
                if (isset($currentCats[$mid])) {
                    $semanticScore += 15;
                    $reasons[] = '同分类';
                    break;
                }
            }

            // Tag overlap (up to 2 tags counted)
            $sharedTagCount = 0;
            foreach ($candTags[$cid] ?? [] as $mid) {
                if (isset($currentTags[$mid])) {
                    $sharedTagCount++;
                }
            }
            if ($sharedTagCount > 0) {
                $semanticScore += min(20, $sharedTagCount * 10);
                $reasons[] = sprintf('共享 %d 个标签', $sharedTagCount);
            }

            // Title token overlap (lightweight CJK bigrams + Latin words)
            if ($currentTokens !== []) {
                $candTokens = self::extractTokens($candTitleLower . ' ' . $candKw);
                $overlap = count(array_intersect($currentTokens, $candTokens));
                if ($overlap > 0) {
                    $semanticScore += min(18, $overlap * 4);
                    if (!in_array('关键词匹配', $reasons, true) && $reasons === []) {
                        $reasons[] = '标题语义相近';
                    }
                }
            }

            if ($semanticScore <= 0) {
                continue;
            }

            $score = $semanticScore;
            if ($isCornerstone === 1) {
                $score += 18;
                $reasons[] = '★ 基石内容';
            }
            if ($inLinks === 0) {
                $score += 10;
                $reasons[] = '孤岛待救';
            }

            if ($score < 10) {
                continue;
            }

            if ($suggestedAnchor === '') {
                $suggestedAnchor = $candTitle;
            }

            $results[] = [
                'cid' => $cid,
                'title' => $candTitle,
                'url' => $url,
                'anchor' => $suggestedAnchor,
                'score' => min(100, $score),
                'incoming_links' => $inLinks,
                'is_cornerstone' => $isCornerstone,
                'reasons' => array_slice(array_values(array_unique($reasons)), 0, 3)
            ];
        }

        usort($results, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            if ($a['is_cornerstone'] !== $b['is_cornerstone']) {
                return $b['is_cornerstone'] <=> $a['is_cornerstone'];
            }

            return $a['incoming_links'] <=> $b['incoming_links'];
        });

        return array_slice($results, 0, $limit);
    }

    /**
     * Fetch persisted inbound and outbound internal link edges for a single post/page.
     *
     * @return array{
     *   incoming: array<int, array{cid: int, title: string, type: string, anchor: string}>,
     *   outgoing: array<int, array{cid: int, title: string, type: string, anchor: string}>
     * }
     */
    public static function inspectLinksForPost(Db $db, Options $options, int $cid): array
    {
        unset($options);
        if ($cid <= 0) {
            return ['incoming' => [], 'outgoing' => []];
        }

        $incoming = [];
        $outgoing = [];

        try {
            $inRows = $db->fetchAll(
                $db
                    ->select('l.source_cid AS cid', 'l.anchor_text', 'c.title', 'c.type')
                    ->from('table.' . DatabaseMigrator::TABLE_LINKS . ' AS l')
                    ->join('table.contents AS c', 'c.cid = l.source_cid', Db::INNER_JOIN)
                    ->where('l.target_cid = ?', $cid)
                    ->order('l.id', Db::SORT_DESC)
                    ->limit(30)
            );
            foreach ($inRows as $row) {
                if (is_array($row) && isset($row['cid'], $row['title'])) {
                    $incoming[] = [
                        'cid' => (int) $row['cid'],
                        'title' => (string) $row['title'],
                        'type' => (string) ($row['type'] ?? 'post'),
                        'anchor' => (string) ($row['anchor_text'] ?? '')
                    ];
                }
            }

            $outRows = $db->fetchAll(
                $db
                    ->select('l.target_cid AS cid', 'l.anchor_text', 'c.title', 'c.type')
                    ->from('table.' . DatabaseMigrator::TABLE_LINKS . ' AS l')
                    ->join('table.contents AS c', 'c.cid = l.target_cid', Db::INNER_JOIN)
                    ->where('l.source_cid = ?', $cid)
                    ->order('l.id', Db::SORT_DESC)
                    ->limit(30)
            );
            foreach ($outRows as $row) {
                if (is_array($row) && isset($row['cid'], $row['title'])) {
                    $outgoing[] = [
                        'cid' => (int) $row['cid'],
                        'title' => (string) $row['title'],
                        'type' => (string) ($row['type'] ?? 'post'),
                        'anchor' => (string) ($row['anchor_text'] ?? '')
                    ];
                }
            }
        } catch (Throwable $e) {
            DiagnosticLogger::record('link_inspect', $e->getMessage(), $cid);
        }

        return ['incoming' => $incoming, 'outgoing' => $outgoing];
    }

    /**
     * Extract Latin words (>=3 chars) and CJK bigrams for lightweight zero-dependency similarity scoring.
     *
     * @return array<int, string>
     */
    private static function extractTokens(string $text): array
    {
        $tokens = [];
        $lower = TextHelper::strtolower(TextHelper::collapseWhitespace($text));
        if ($lower === '') {
            return [];
        }

        if (preg_match_all('/[a-z0-9]{3,}/i', $lower, $latin) > 0) {
            foreach ($latin[0] as $w) {
                $tokens[$w] = $w;
            }
        }
        if (preg_match_all('/[\x{4E00}-\x{9FFF}]{2,}/u', $lower, $cjk) > 0) {
            foreach ($cjk[0] as $seg) {
                $len = TextHelper::strlen($seg);
                for ($i = 0; $i < ($len - 1) && $i < 24; $i++) {
                    $bi = TextHelper::substr($seg, $i, 2);
                    $tokens[$bi] = $bi;
                }
            }
        }

        return array_values($tokens);
    }
}
