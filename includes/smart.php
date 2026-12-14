<?php
/**
 * ProStock "smart" features in plain PHP (no Python, no extensions beyond the PHP core).
 *
 * These are PHP versions of the algorithms in python_service/app.py, so every feature works on
 * free shared hosting (InfinityFree and similar) where a Python server cannot run:
 *
 *  - smart_search_rank()   TF-IDF over words + character 3-grams, ranked by cosine similarity.
 *                          The 3-grams make it typo tolerant ("hedphones" still finds headphones).
 *  - smart_did_you_mean()  Spelling suggestion for a search with no results (catalog vocabulary
 *                          + Levenshtein distance).
 *  - smart_recommend()     "Frequently bought together": co-purchase counts from past orders,
 *                          a Jaccard score, same-category and rating boosts.
 *  - smart_forecast()      Seller restock forecast: sales per day over 30 days, days until the
 *                          stock runs out, reorder quantity for a 21-day horizon and a trend
 *                          (least-squares slope over 4 weekly buckets: Rising / Steady / Cooling).
 *
 * Everything works on arrays that the caller already loaded, so each call is a few milliseconds
 * for a catalog of a few hundred products.
 */

if (!function_exists('smart_tokenize')) {

    /** Lower-case words (2+ letters) plus character 3-grams of each word ("^he", "hea", ... "es$"). */
    function smart_tokenize(string $text): array
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^a-z0-9\s]+/u', ' ', $text);
        $words = array_values(array_filter(preg_split('/\s+/', (string) $text), function ($w) {
            return strlen($w) >= 2;
        }));
        $tokens = $words;
        foreach ($words as $w) {
            if (strlen($w) >= 3) {
                $padded = '^' . $w . '$';
                $n = strlen($padded) - 2;
                for ($i = 0; $i < $n; $i++) {
                    $tokens[] = substr($padded, $i, 3);
                }
            }
        }
        return $tokens;
    }

    /** Normalised TF-IDF vector: (1 + ln tf) * (ln((N+1)/(df+1)) + 1), divided by its length. */
    function smart_tfidf(array $tokens, array $df, int $nDocs): array
    {
        $vec = [];
        $sq = 0.0;
        foreach (array_count_values($tokens) as $t => $count) {
            $idf = log(($nDocs + 1) / (($df[$t] ?? 0) + 1)) + 1.0;
            $v = (1.0 + log($count)) * $idf;
            $vec[$t] = $v;
            $sq += $v * $v;
        }
        $norm = sqrt($sq) ?: 1.0;
        foreach ($vec as $t => $v) {
            $vec[$t] = $v / $norm;
        }
        return $vec;
    }

    /**
     * Rank products for a search text. $products rows need: id, name, and optionally
     * category_name (or category), store_name, description, stock_quantity.
     * Returns [['id' => int, 'score' => float], ...] best first, only scores above $minScore.
     */
    function smart_search_rank(array $products, string $query, int $limit = 8, float $minScore = 0.06): array
    {
        $qTokens = smart_tokenize($query);
        if (!$qTokens || !$products) {
            return [];
        }
        $docs = [];
        $df = [];
        foreach ($products as $p) {
            $name = (string) ($p['name'] ?? '');
            $text = $name . ' ' . $name . ' '                           // title counts double
                . ($p['category_name'] ?? ($p['category'] ?? '')) . ' '
                . ($p['store_name'] ?? '') . ' '
                . mb_substr((string) ($p['description'] ?? ''), 0, 400);  // keeps it fast on long texts
            $toks = smart_tokenize($text);
            $docs[] = $toks;
            foreach (array_unique($toks) as $t) {
                $df[$t] = ($df[$t] ?? 0) + 1;
            }
        }
        $n = count($docs);
        $qVec = smart_tfidf($qTokens, $df, $n);
        $scored = [];
        foreach ($products as $i => $p) {
            $dVec = smart_tfidf($docs[$i], $df, $n);
            $sim = 0.0;
            foreach ($qVec as $t => $qv) {
                if (isset($dVec[$t])) {
                    $sim += $qv * $dVec[$t];
                }
            }
            if ($sim > $minScore) {
                $bonus = ((int) ($p['stock_quantity'] ?? 0)) > 0 ? 0.05 : -0.05;
                $scored[] = ['id' => (int) $p['id'], 'score' => round($sim + $bonus, 4)];
            }
        }
        usort($scored, function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });
        return array_slice($scored, 0, max(1, $limit));
    }

    /**
     * "Did you mean …?" for a search that found nothing: each word of the query is replaced by the
     * closest word from the catalog (product names, categories, stores) when it is close enough.
     * Returns the corrected text, or null when nothing better was found.
     */
    function smart_did_you_mean(array $products, string $query): ?string
    {
        $vocab = [];
        foreach ($products as $p) {
            $text = ($p['name'] ?? '') . ' ' . ($p['category_name'] ?? '') . ' ' . ($p['store_name'] ?? '');
            foreach (preg_split('/[^a-z0-9]+/', mb_strtolower($text, 'UTF-8')) as $w) {
                if (strlen($w) >= 3) {
                    $vocab[$w] = ($vocab[$w] ?? 0) + 1;
                }
            }
        }
        if (!$vocab) {
            return null;
        }
        $words = preg_split('/\s+/', trim(mb_strtolower($query, 'UTF-8')));
        $changed = false;
        $out = [];
        foreach ($words as $w) {
            $clean = preg_replace('/[^a-z0-9]+/', '', $w);
            if ($clean === '' || isset($vocab[$clean]) || strlen($clean) < 3 || strlen($clean) > 40) {
                $out[] = $w;
                continue;
            }
            $best = null;
            $bestDist = PHP_INT_MAX;
            $bestFreq = 0;
            foreach ($vocab as $v => $freq) {
                if (abs(strlen($v) - strlen($clean)) > 3) {
                    continue;
                }
                $d = levenshtein($clean, $v);
                if ($d < $bestDist || ($d === $bestDist && $freq > $bestFreq)) {
                    $best = $v;
                    $bestDist = $d;
                    $bestFreq = $freq;
                }
            }
            // allow 1 edit for short words, 2 for longer ones
            if ($best !== null && $bestDist <= (strlen($clean) <= 5 ? 1 : 2)) {
                $out[] = $best;
                $changed = true;
            } else {
                $out[] = $w;
            }
        }
        return $changed ? implode(' ', $out) : null;
    }

    /**
     * "Frequently bought together". $products rows need: id, category_id, stock_quantity, avg_rating.
     * $baskets is a list of product-id lists (one per past order with 2+ items).
     * Returns [['id', 'score', 'reason', 'co_count'], ...] best first.
     */
    function smart_recommend(array $targetIds, array $products, array $baskets, int $limit = 4): array
    {
        $targets = array_fill_keys(array_map('intval', $targetIds), true);
        if (!$targets || !$products) {
            return [];
        }
        $byId = [];
        foreach ($products as $p) {
            $byId[(int) $p['id']] = $p;
        }
        $targetCats = [];
        foreach (array_keys($targets) as $tid) {
            if (isset($byId[$tid])) {
                $targetCats[(int) ($byId[$tid]['category_id'] ?? 0)] = true;
            }
        }
        $co = [];
        $freq = [];
        foreach ($baskets as $basket) {
            $set = array_fill_keys(array_map('intval', $basket), true);
            foreach ($set as $item => $_) {
                $freq[$item] = ($freq[$item] ?? 0) + 1;
            }
            if (array_intersect_key($set, $targets)) {
                foreach ($set as $item => $_) {
                    if (!isset($targets[$item])) {
                        $co[$item] = ($co[$item] ?? 0) + 1;
                    }
                }
            }
        }
        $targetFreq = 0;
        foreach (array_keys($targets) as $tid) {
            $targetFreq += $freq[$tid] ?? 1;
        }
        $recs = [];
        foreach ($byId as $pid => $p) {
            if (isset($targets[$pid]) || (int) ($p['stock_quantity'] ?? 0) <= 0) {
                continue;
            }
            $c = $co[$pid] ?? 0;
            $f = max(1, $freq[$pid] ?? 1);
            $sameCat = isset($targetCats[(int) ($p['category_id'] ?? 0)]) ? 1.0 : 0.0;
            $rating = (float) ($p['avg_rating'] ?? 0);
            $jaccard = $c / ($f + $targetFreq - $c + 1);
            $score = $c * 2.5 + $jaccard * 3.0 + $sameCat * 1.1 + $rating * 0.15;
            $recs[] = [
                'id' => $pid,
                'score' => round($score, 4),
                'reason' => $c > 0 ? 'Frequently bought together' : ($sameCat ? 'Same category pick' : 'Popular pairing'),
                'co_count' => $c,
            ];
        }
        usort($recs, function ($a, $b) {
            return [$b['score'], $b['co_count']] <=> [$a['score'], $a['co_count']];
        });
        return array_slice($recs, 0, max(1, $limit));
    }

    /** Least-squares slope of y over x = 0, 1, 2, ... */
    function smart_slope(array $y): float
    {
        $n = count($y);
        if ($n < 2) {
            return 0.0;
        }
        $mx = ($n - 1) / 2;
        $my = array_sum($y) / $n;
        $num = $den = 0.0;
        foreach ($y as $x => $v) {
            $num += ($x - $mx) * ($v - $my);
            $den += ($x - $mx) ** 2;
        }
        return $den > 0 ? $num / $den : 0.0;
    }

    /**
     * Seller restock forecast. $products: id, name, price, stock_quantity.
     * $sales: product_id, quantity, created_at (not-cancelled order lines, any age; only the last
     * 30 days are used). Same output shape as the Python service.
     */
    function smart_forecast(array $products, array $sales, int $horizonDays = 21): array
    {
        $horizonDays = max(7, min(60, $horizonDays));
        $now = time();
        $cutoff = $now - 30 * 86400;
        $sold = [];
        $weeks = [];
        foreach ($sales as $s) {
            $ts = strtotime((string) ($s['created_at'] ?? ''));
            if ($ts === false || $ts < $cutoff) {
                continue;
            }
            $pid = (int) $s['product_id'];
            $qty = (float) ($s['quantity'] ?? 0);
            $sold[$pid] = ($sold[$pid] ?? 0) + $qty;
            $daysAgo = max(0, (int) floor(($now - $ts) / 86400));
            $week = min(3, intdiv($daysAgo, 7));
            $weeks[$pid] = $weeks[$pid] ?? [0.0, 0.0, 0.0, 0.0];
            $weeks[$pid][3 - $week] += $qty;   // oldest week first
        }

        $items = [];
        $critical = $reorder = $units = 0;
        $value = 0.0;
        foreach ($products as $p) {
            $pid = (int) $p['id'];
            $stock = max(0, (int) ($p['stock_quantity'] ?? 0));
            $price = (float) ($p['price'] ?? 0);
            $sold30 = (int) ($sold[$pid] ?? 0);
            $velocity = $sold30 / 30.0;

            $trend = 'Steady';
            if ($sold30 >= 2 && isset($weeks[$pid])) {
                $slope = smart_slope($weeks[$pid]);
                if ($slope > 0.35) {
                    $trend = 'Rising';
                } elseif ($slope < -0.35) {
                    $trend = 'Cooling';
                }
            }

            if ($velocity > 0) {
                $daysLeft = round($stock / $velocity, 1);
                $reorderQty = max(0, (int) ceil($velocity * $horizonDays) - $stock);
            } else {
                $daysLeft = null;
                $reorderQty = $stock < 5 ? max(0, 15 - $stock) : 0;
            }

            if ($stock === 0 || ($daysLeft !== null && $daysLeft <= 5)) {
                $urgency = 'Critical';
                $critical++;
            } elseif ($stock < 10 || ($daysLeft !== null && $daysLeft <= 14)) {
                $urgency = 'Reorder Soon';
                $reorder++;
            } elseif ($velocity == 0 && $stock >= 10) {
                $urgency = 'Slow Moving';
            } else {
                $urgency = 'Healthy';
            }
            $units += $reorderQty;
            $value += $reorderQty * $price;

            $items[] = [
                'id' => $pid,
                'name' => (string) ($p['name'] ?? ''),
                'stock' => $stock,
                'price' => $price,
                'sold_30d' => $sold30,
                'daily_velocity' => round($velocity, 2),
                'days_until_stockout' => $daysLeft,
                'recommended_reorder' => $reorderQty,
                'urgency' => $urgency,
                'trend' => $trend,
            ];
        }
        $rank = ['Critical' => 0, 'Reorder Soon' => 1, 'Healthy' => 2, 'Slow Moving' => 3];
        usort($items, function ($a, $b) use ($rank) {
            return [$rank[$a['urgency']] ?? 9, -$a['sold_30d'], $a['stock']]
                <=> [$rank[$b['urgency']] ?? 9, -$b['sold_30d'], $b['stock']];
        });
        return [
            'summary' => [
                'critical_count' => $critical,
                'reorder_count' => $reorder,
                'total_recommended_units' => $units,
                'estimated_restock_value' => round($value, 2),
            ],
            'items' => $items,
        ];
    }
}

if (!function_exists('smart_keep_close')) {
    /**
     * Keep only results that score close to the best one (default: at least 60% of the top score).
     * Used when showing "close matches" to shoppers, so one good hit isn't followed by loose guesses.
     */
    function smart_keep_close(array $ranked, float $ratio = 0.6): array
    {
        if (!$ranked) {
            return [];
        }
        $cut = $ranked[0]['score'] * $ratio;
        return array_values(array_filter($ranked, function ($r) use ($cut) {
            return $r['score'] >= $cut;
        }));
    }
}