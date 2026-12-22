<?php
/**
 * Two ways a store loses money while everything looks up:
 *
 * - a best seller that stopped being buyable (sold out, unpublished, lost its
 *   price), told once, when it happens, with what it was bringing in a day;
 * - shoppers who reach an online payment and never get through it, told when
 *   it is several different people in a row, not one abandoned cart.
 *
 * MageSentinel's check from outside buys one product with one method, so it
 * sees neither: these two are emailed from here even while it does the rest of
 * the alerting. Product names and amounts stay on this site.
 */

defined('ABSPATH') || exit;

final class MageSentinel_Monitor_Revenue_Watch
{
    /** Ranking, each product's state and what the owner was told. Not autoloaded. */
    const STATE = 'magesentinel_monitor_best_sellers';
    const STUCK = 'magesentinel_monitor_stuck';
    const RANK_DAYS = 90;
    const TOP = 20;
    /** Only the first few are worth an email of their own; the rest show in the health check and the weekly summary. */
    const ALERT_TOP = 5;
    /** A product somebody bought once or twice is not a best seller, wherever it ranks. */
    const ALERT_MIN_ORDERS = 3;
    /** Payment methods that wait for money by design. */
    const OFFLINE = ['bacs', 'cheque', 'cod', 'magesentinel_test', ''];
    /** An unpaid order younger than this may belong to somebody still typing a card number. */
    const UNPAID_AFTER = HOUR_IN_SECONDS;

    public static function boot(): void
    {
        add_action('admin_post_magesentinel_intended', [self::class, 'intended_answer']);
    }

    // ------------------------------------------------------------ best sellers

    /**
     * What sold, per product and variation, best revenue first. From
     * WooCommerce's own analytics table, which is indexed for this; from the
     * latest 1,000 orders' items where analytics are switched off.
     *
     * @return array<int,array{product:int,variation:int,qty:int,revenue:float,recent:float,orders:int}>
     */
    public static function sales_by_product(int $days, int $limit = 2000): array
    {
        global $wpdb;
        $now = time();
        // The analytics table keeps the store's local time.
        $since = wp_date('Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS);
        $recent = wp_date('Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS);
        $unsold = "'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-refunded', 'wc-checkout-draft', 'trash', 'wc-trash'";
        $ids = MageSentinel_Monitor::test_order_ids();
        $tests = $ids ? implode(',', array_map('intval', $ids)) : '0';
        $rows = [];
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- read-only aggregates; names are fixed or from order_sql(), ids are integers
        if (get_option('woocommerce_analytics_enabled', 'yes') !== 'no') {
            $silent = $wpdb->suppress_errors(true);
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT l.product_id AS product, l.variation_id AS variation, SUM(l.product_qty) AS qty, SUM(l.product_net_revenue) AS revenue,
                        SUM(CASE WHEN l.date_created > %s THEN l.product_net_revenue ELSE 0 END) AS recent, COUNT(DISTINCT l.order_id) AS orders
                 FROM {$wpdb->prefix}wc_order_product_lookup l
                 JOIN {$wpdb->prefix}wc_order_stats s ON s.order_id = l.order_id
                 WHERE l.date_created > %s AND s.status NOT IN ({$unsold}) AND l.order_id NOT IN ({$tests})
                 GROUP BY l.product_id, l.variation_id HAVING qty > 0 ORDER BY revenue DESC LIMIT %d",
                $recent, $since, $limit
            ), ARRAY_A);
            $wpdb->suppress_errors($silent);
        }
        if (!$rows) {
            $q = MageSentinel_Monitor::order_sql();
            $meta = "{$wpdb->prefix}woocommerce_order_itemmeta";
            // Not wrapped in prepare(): the shared order filter can hold a LIKE of its own.
            $cut = $wpdb->prepare('%s', gmdate('Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS));
            $rows = $wpdb->get_results(
                "SELECT p.meta_value AS product, v.meta_value AS variation, SUM(n.meta_value) AS qty, SUM(t.meta_value) AS revenue,
                        SUM(CASE WHEN x.created > {$cut} THEN t.meta_value ELSE 0 END) AS recent, COUNT(DISTINCT x.id) AS orders
                 FROM (SELECT {$q['id']} AS id, {$q['date']} AS created FROM {$q['from']}
                       WHERE " . MageSentinel_Monitor::real_order_sql($q) . " AND {$q['status']} NOT IN ({$unsold})
                         AND " . MageSentinel_Monitor::date_sql($q, $now - $days * DAY_IN_SECONDS, $now) . "
                       ORDER BY {$q['date']} DESC LIMIT 1000) x
                 JOIN {$wpdb->prefix}woocommerce_order_items i ON i.order_id = x.id AND i.order_item_type = 'line_item'
                 JOIN {$meta} p ON p.order_item_id = i.order_item_id AND p.meta_key = '_product_id'
                 LEFT JOIN {$meta} v ON v.order_item_id = i.order_item_id AND v.meta_key = '_variation_id'
                 LEFT JOIN {$meta} n ON n.order_item_id = i.order_item_id AND n.meta_key = '_qty'
                 LEFT JOIN {$meta} t ON t.order_item_id = i.order_item_id AND t.meta_key = '_line_total'
                 GROUP BY p.meta_value, v.meta_value ORDER BY revenue DESC LIMIT " . (int) $limit,
                ARRAY_A
            );
        }
        // phpcs:enable
        return array_map(static function ($r) {
            return ['product' => (int) $r['product'], 'variation' => (int) $r['variation'], 'qty' => (int) $r['qty'], 'revenue' => (float) $r['revenue'], 'recent' => (float) $r['recent'], 'orders' => (int) $r['orders']];
        }, (array) $rows);
    }

    /** @return array<int,array{orders:int,per_day:float}> The best sellers by revenue, variations counted under their product. */
    private static function ranking(): array
    {
        $by = [];
        foreach (self::sales_by_product(self::RANK_DAYS) as $r) {
            if (!$r['product']) continue;
            $p = $by[$r['product']] ?? ['revenue' => 0.0, 'recent' => 0.0, 'orders' => 0];
            $by[$r['product']] = ['revenue' => $p['revenue'] + $r['revenue'], 'recent' => $p['recent'] + $r['recent'], 'orders' => $p['orders'] + $r['orders']];
        }
        uasort($by, static function ($a, $b) { return $b['revenue'] <=> $a['revenue']; });
        return array_map(static function ($p) {
            return ['orders' => $p['orders'], 'per_day' => $p['recent'] / 30];
        }, array_slice($by, 0, self::TOP, true));
    }

    /**
     * Why nobody can buy this product: '' when they can, null when it is not
     * ours to say (sold on another site, or too many variations to read).
     */
    public static function reason(int $id): ?string
    {
        $status = get_post_status($id);
        if ($status === false || $status === 'trash') return 'deleted';
        $product = wc_get_product($id);
        if (!$product) return null;
        if ($product->is_type(['external', 'grouped'])) return null;
        if ($status !== 'publish') return 'unpublished';
        if (!$product->is_type('variable')) return self::unit_reason($product);
        $children = $product->get_children();
        if (!$children) return 'no_variation';
        $first = '';
        foreach (array_slice($children, 0, 100) as $child) {
            $v = wc_get_product($child);
            if (!$v) continue;
            $why = $v->get_status() === 'publish' ? self::unit_reason($v) : 'no_variation';
            if ($why === '') return '';
            // Of several reasons, the one that says most: sold out over switched off.
            if ($first === '' || $why === 'out_of_stock') $first = $why;
        }
        return count($children) > 100 ? null : ($first ?: 'no_variation');
    }

    private static function unit_reason(WC_Product $p): string
    {
        if ((string) $p->get_price() === '') return 'no_price';
        if (!$p->is_in_stock()) return 'out_of_stock';
        return $p->is_purchasable() ? '' : 'not_purchasable';
    }

    public static function reason_label(string $reason): string
    {
        switch ($reason) {
            case 'deleted': return __('deleted', 'magesentinel-monitor');
            case 'unpublished': return __('not published', 'magesentinel-monitor');
            case 'no_price': return __('has no price', 'magesentinel-monitor');
            case 'out_of_stock': return __('out of stock', 'magesentinel-monitor');
            case 'no_variation': return __('no variation on sale', 'magesentinel-monitor');
            default: return __('cannot be added to the cart', 'magesentinel-monitor');
        }
    }

    /** @return array{at:int,ranked_at:int,products:array<int,array<string,mixed>>} */
    public static function state(): array
    {
        $s = get_option(self::STATE, []);
        return [
            'at' => isset($s['at']) ? (int) $s['at'] : 0,
            'ranked_at' => isset($s['ranked_at']) ? (int) $s['ranked_at'] : 0,
            'products' => isset($s['products']) && is_array($s['products']) ? $s['products'] : [],
        ];
    }

    /**
     * One reading: rank once a day, look at each product once an hour, and
     * after a quarter of an hour again at one that just turned, so a product
     * saved half-way through an edit is not news.
     *
     * Only the turn counts. A product first seen unbuyable was that way before
     * we looked, perhaps on purpose, and is listed but never emailed.
     */
    public static function read(int $now): array
    {
        $s = self::state();
        $suspects = array_filter($s['products'], static function ($p) { return !empty($p['suspect']); });
        if (!$suspects && $now - $s['at'] < 55 * MINUTE_IN_SECONDS) return $s;
        if ($now - $s['ranked_at'] >= 20 * HOUR_IN_SECONDS) {
            $s['products'] = self::rerank($s['products'], $now);
            $s['ranked_at'] = $now;
        }
        foreach ($s['products'] as $id => $p) {
            $reason = self::reason((int) $id);
            if ($reason === null) continue;
            $name = get_the_title((int) $id);
            if ($name !== '') $p['name'] = html_entity_decode(wp_strip_all_tags($name), ENT_QUOTES, 'UTF-8');
            $s['products'][$id] = self::step($p, $reason, $now);
        }
        $s['at'] = $now;
        update_option(self::STATE, $s, false);
        return $s;
    }

    /** The day's ranking over the old states. Products that left it while unbuyable stay until they are fixed: being unbuyable is why they left. */
    private static function rerank(array $old, int $now): array
    {
        $out = [];
        $rank = 0;
        foreach (self::ranking() as $id => $r) {
            $rank++;
            $p = $old[$id] ?? [];
            $p['rank'] = $rank;
            $p['orders'] = $r['orders'];
            // What it brought in before it stopped, not the average as it sinks.
            if (empty($p['reason']) && empty($p['suspect'])) $p['per_day'] = round($r['per_day'], 2);
            $out[$id] = $p;
        }
        foreach ($old as $id => $p) {
            if (!isset($out[$id]) && !empty($p['reason']) && (int) $p['since'] > $now - self::RANK_DAYS * DAY_IN_SECONDS) $out[$id] = ['rank' => 99] + $p;
        }
        return $out;
    }

    /** One product's next state. `tell` is a message still owed to the owner: 'down', 'up' or ''. */
    public static function step(array $p, string $reason, int $now): array
    {
        $p += ['name' => '', 'rank' => 99, 'orders' => 0, 'per_day' => 0.0, 'reason' => '', 'since' => 0, 'seen_ok' => false, 'suspect' => 0, 'told_at' => 0, 'down_told' => false, 'intended' => false, 'tell' => ''];
        if ($reason === '') {
            $p['tell'] = $p['down_told'] ? 'up' : '';
            $p['reason'] = '';
            $p['since'] = 0;
            $p['suspect'] = 0;
            $p['intended'] = false;
            $p['seen_ok'] = true;
            return $p;
        }
        if ($p['reason'] !== '') { $p['reason'] = $reason; return $p; }
        if ($p['seen_ok'] && !$p['suspect']) { $p['suspect'] = $now; return $p; }
        $p['reason'] = $reason;
        $p['since'] = $p['suspect'] ?: $now;
        $p['suspect'] = 0;
        // Stock that comes and goes all day is one email a day.
        if ($p['seen_ok'] && $p['rank'] <= self::ALERT_TOP && $p['orders'] >= self::ALERT_MIN_ORDERS && $now - $p['told_at'] >= DAY_IN_SECONDS) $p['tell'] = 'down';
        return $p;
    }

    /** @return array<int,array<string,mixed>> Best sellers nobody can buy now and nobody marked as intended, best first. */
    public static function unbuyable(): array
    {
        $out = array_filter(self::state()['products'], static function ($p) { return !empty($p['reason']) && empty($p['intended']); });
        uasort($out, static function ($a, $b) { return $a['rank'] <=> $b['rank']; });
        return $out;
    }

    /** Email the turns that are owed one. $mail is Self_Check's sender; with emails off nothing is owed. */
    public static function tell(array $s, bool $on, callable $mail): void
    {
        $down = array_filter($s['products'], static function ($p) { return ($p['tell'] ?? '') === 'down'; });
        $up = array_filter($s['products'], static function ($p) { return ($p['tell'] ?? '') === 'up'; });
        if (!$down && !$up) return;
        $now = time();
        if (!$on || !$down || $mail(self::down_email($down))) {
            foreach ($down as $id => $p) $s['products'][$id] = ['tell' => '', 'down_told' => $on, 'told_at' => $on ? $now : $p['told_at']] + $p;
        }
        if (!$on || !$up || $mail(self::up_email($up))) {
            foreach ($up as $id => $p) $s['products'][$id] = ['tell' => '', 'down_told' => false] + $p;
        }
        update_option(self::STATE, $s, false);
    }

    public static function money(float $n, string $currency = ''): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($n, ['decimals' => 0] + ($currency !== '' ? ['currency' => $currency] : []))), ENT_QUOTES, 'UTF-8');
    }

    private static function host(): string
    {
        return (string) wp_parse_url(home_url(), PHP_URL_HOST);
    }

    /** The address of the product's edit screen; get_edit_post_link() answers nothing in cron, where nobody is logged in. */
    public static function edit_url(int $id): string
    {
        return admin_url('post.php?post=' . $id . '&action=edit');
    }

    /** @return array{subject:string,body:string} */
    private static function down_email(array $products): array
    {
        $lines = [sprintf(/* translators: %s: host name */ _n('One of your best sellers on %s cannot be bought any more:', 'Some of your best sellers on %s cannot be bought any more:', count($products), 'magesentinel-monitor'), self::host()), ''];
        foreach ($products as $id => $p) {
            $lines[] = '• ' . $p['name'] . ': ' . self::reason_label($p['reason'])
                . ($p['per_day'] >= 1 ? '. ' . sprintf(/* translators: %s: amount of money */ __('It was bringing in about %s a day.', 'magesentinel-monitor'), self::money((float) $p['per_day'])) : '');
            if ($p['reason'] !== 'deleted') $lines[] = '  ' . self::edit_url((int) $id);
        }
        $lines[] = '';
        $lines[] = __('The amount is an estimate from its last 30 days. If you meant to stop selling it, mark it as intended on the overview and it leaves the list.', 'magesentinel-monitor');
        $lines[] = admin_url('admin.php?page=' . MageSentinel_Monitor_Admin::SLUG);
        $first = reset($products);
        return [
            'subject' => sprintf(/* translators: %1$s: host name, %2$s: product name */ _n('[%1$s] Best seller cannot be bought: %2$s', '[%1$s] Best sellers cannot be bought: %2$s and more', count($products), 'magesentinel-monitor'), self::host(), $first['name']),
            'body' => implode("\n", array_merge($lines, MageSentinel_Monitor_Self_Check::footer())),
        ];
    }

    /** @return array{subject:string,body:string} */
    private static function up_email(array $products): array
    {
        $names = array_column($products, 'name');
        $lines = [sprintf(/* translators: %s: host name */ __('On sale again on %s:', 'magesentinel-monitor'), self::host()), ''];
        foreach ($names as $n) $lines[] = '• ' . $n;
        return [
            'subject' => sprintf(/* translators: %1$s: host name, %2$s: product names */ __('[%1$s] On sale again: %2$s', 'magesentinel-monitor'), self::host(), implode(', ', array_slice($names, 0, 2))),
            'body' => implode("\n", array_merge($lines, MageSentinel_Monitor_Self_Check::footer())),
        ];
    }

    /** "Intended": the owner stopped selling it. Off the list until it is on sale again. */
    public static function intended_answer(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_die(esc_html__('Not allowed.', 'magesentinel-monitor'));
        check_admin_referer('magesentinel_intended');
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        $s = self::state();
        if (!empty($s['products'][$id]['reason'])) {
            $s['products'][$id]['intended'] = true;
            $s['products'][$id]['tell'] = '';
            update_option(self::STATE, $s, false);
        }
        wp_safe_redirect(admin_url('admin.php?page=' . MageSentinel_Monitor_Admin::SLUG));
        exit;
    }

    public static function intended_url(int $id): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=magesentinel_intended&id=' . $id), 'magesentinel_intended');
    }

    /** The health row, or null while there is no ranking (a new store, or one with no sales). */
    public static function best_sellers_row(): ?array
    {
        $n = count(self::state()['products']);
        if ($n === 0) return null;
        $row = ['key' => 'best_sellers', 'icon' => 'cart', 'label' => __('Best sellers on sale', 'magesentinel-monitor')];
        $off = self::unbuyable();
        if (!$off) return $row + ['state' => 'good', 'summary' => sprintf(/* translators: %d: number of products */ _n('Your %d best-selling product can be bought.', 'Your %d best-selling products can be bought.', $n, 'magesentinel-monitor'), $n)];
        $names = [];
        foreach (array_slice($off, 0, 3, true) as $p) $names[] = '«' . $p['name'] . '» (' . self::reason_label($p['reason']) . ')';
        $day = array_sum(array_column($off, 'per_day'));
        return $row + [
            'state' => 'watch',
            'summary' => sprintf(/* translators: %1$d: products that cannot be bought, %2$d: products checked, %3$s: their names */ __('%1$d of your %2$d best sellers cannot be bought: %3$s.', 'magesentinel-monitor'), count($off), $n, implode(', ', $names) . (count($off) > 3 ? ', …' : ''))
                . ($day >= 1 ? ' ' . sprintf(/* translators: %s: amount of money */ __('Together they brought in about %s a day.', 'magesentinel-monitor'), self::money($day)) : ''),
            'link' => count($off) === 1 ? self::edit_url((int) key($off)) : admin_url('edit.php?post_type=product'),
        ];
    }

    // ------------------------------------------------------- unfinished payments

    /**
     * Checkout orders of an online payment method created in (from, to].
     *
     * WooCommerce cancels unpaid orders on its own after the hold-stock time
     * (an hour by default), so an unpaid order is a pending one or a cancelled
     * one that was never paid. Orders made in the admin, by subscriptions or
     * through the REST API are not a shopper at the checkout.
     *
     * @return array{from:string,where:string,method:string,title:string,paid:string,unpaid:string,currency:string,who:string,q:array<string,mixed>}
     */
    private static function payment_sql(int $from, int $to): array
    {
        global $wpdb;
        $q = MageSentinel_Monitor::order_sql();
        if ($q['hpos']) {
            $join = "LEFT JOIN {$wpdb->prefix}wc_order_operational_data d ON d.order_id = o.id";
            $c = ['method' => 'o.payment_method', 'title' => 'o.payment_method_title', 'via' => 'd.created_via', 'paid_at' => 'd.date_paid_gmt', 'currency' => 'o.currency', 'who' => 'o.billing_email', 'total' => 'o.total_amount'];
        } else {
            $join = '';
            $c = [];
            foreach (['method' => '_payment_method', 'title' => '_payment_method_title', 'via' => '_created_via', 'paid_at' => '_date_paid', 'currency' => '_order_currency', 'who' => '_billing_email', 'total' => '_order_total'] as $k => $key) {
                $join .= " LEFT JOIN {$wpdb->postmeta} m_{$k} ON m_{$k}.post_id = o.ID AND m_{$k}.meta_key = '{$key}'";
                $c[$k] = "m_{$k}.meta_value";
            }
        }
        $offline = implode(',', array_map(static function ($m) use ($wpdb) { return $wpdb->prepare('%s', $m); }, self::OFFLINE));
        $never = "COALESCE({$c['paid_at']}, '') = ''";
        if ($q['hpos']) $never = "{$c['paid_at']} IS NULL";
        return $c + [
            'q' => $q,
            'from' => $q['from'] . ' ' . $join,
            'where' => MageSentinel_Monitor::real_order_sql($q) . ' AND ' . MageSentinel_Monitor::date_sql($q, $from, $to)
                . " AND {$c['via']} IN ('checkout', 'store-api') AND COALESCE({$c['method']}, '') NOT IN ({$offline}) AND {$q['status']} <> 'wc-failed'",
            'unpaid' => "({$q['status']} IN ('wc-pending', 'wc-cancelled') AND {$never})",
        ];
    }

    /**
     * Payment methods that shoppers reach and do not get through.
     *
     * Counted in people, not orders: one shopper trying four times is one, and
     * one who came back and paid is none. Every method loses some shoppers at
     * its door, more so the ones on another site, so each is held against its
     * own two weeks before. Two shapes count:
     *  - busy: five or more people in a day, at least half of those who tried,
     *    and well above what that method usually loses;
     *  - quiet: the last people in three days, all of them, with nobody paying
     *    in between, when the method's own record makes that a one in fifty.
     *
     * @return array{seen:int,methods:array<string,array{title:string,people:int,orders:int,cancelled:int,hours:int,lost:array<string,float>}>}
     */
    public static function stuck(): array
    {
        $c = get_transient(self::STUCK);
        if (is_array($c)) return $c;
        global $wpdb;
        $now = time();
        $start = $now - 3 * DAY_IN_SECONDS;
        $s = self::payment_sql($start, $now);
        $q = $s['q'];
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- read-only; names come from order_sql() and payment_sql()
        $rows = $wpdb->get_results(
            "SELECT {$q['id']} AS id, {$q['date']} AS created, {$q['status']} AS status, {$s['method']} AS method, {$s['title']} AS title,
                    {$s['currency']} AS currency, {$s['total']} AS total, LOWER({$s['who']}) AS who, {$s['unpaid']} AS unpaid
             FROM {$s['from']} WHERE {$s['where']} ORDER BY {$q['date']} DESC LIMIT 1000",
            ARRAY_A
        );
        $before = [];
        if ($rows) {
            $p = self::payment_sql($start - 14 * DAY_IN_SECONDS, $start);
            // One shopper's retries weigh once here too.
            foreach ((array) $wpdb->get_results(
                "SELECT method, SUM(paid) AS paid, COUNT(*) AS people FROM (
                    SELECT {$p['method']} AS method, LOWER({$p['who']}) AS who, MAX(CASE WHEN {$p['unpaid']} THEN 0 ELSE 1 END) AS paid
                    FROM {$p['from']} WHERE {$p['where']} GROUP BY method, who) t GROUP BY method",
                ARRAY_A
            ) as $r) $before[(string) $r['method']] = ['paid' => (int) $r['paid'], 'people' => (int) $r['people']];
        }
        // phpcs:enable
        $out = ['seen' => count((array) $rows), 'methods' => self::judge((array) $rows, $before, $now)];
        set_transient(self::STUCK, $out, 10 * MINUTE_IN_SECONDS);
        return $out;
    }

    /** The decision on its own, so it can be tested without a store. Rows newest first. */
    public static function judge(array $rows, array $before, int $now): array
    {
        $paidAnywhere = [];
        $by = [];
        foreach ($rows as $r) {
            $who = (string) $r['who'] !== '' ? (string) $r['who'] : '#' . $r['id'];
            $ts = (int) strtotime($r['created'] . ' UTC');
            if (!(int) $r['unpaid']) $paidAnywhere[$who] = true;
            elseif ($now - $ts < self::UNPAID_AFTER) continue;
            $m = (string) $r['method'];
            if (!isset($by[$m][$who])) $by[$m][$who] = ['paid' => false, 'at' => $ts, 'orders' => []];
            if (!(int) $r['unpaid']) $by[$m][$who]['paid'] = true;
            else $by[$m][$who]['orders'][] = $r;
        }
        $out = [];
        foreach ($by as $m => $people) {
            $was = $before[$m] ?? ['paid' => 0, 'people' => 0];
            $usual = $was['people'] > 0 ? 1 - $was['paid'] / $was['people'] : null;
            $day = array_filter($people, static function ($p) use ($now) { return $p['at'] > $now - DAY_IN_SECONDS; });
            $lostToday = array_filter($day, static function ($p) { return !$p['paid']; });
            $share = $day ? count($lostToday) / count($day) : 0.0;
            $busy = count($lostToday) >= 5 && $share >= 0.5
                && ($was['people'] >= 10 ? $share >= $usual + 0.25 : count($lostToday) === count($day));
            // The run of people with nobody paying since; rows, and so people, come newest first.
            $streak = [];
            foreach ($people as $who => $p) { if ($p['paid']) break; $streak[$who] = $p; }
            $quiet = count($streak) >= 4 && $was['paid'] >= 3 && pow(max(0.2, (float) $usual), count($streak)) <= 0.02;
            if (!$busy && !$quiet) continue;
            $who = $busy && count($lostToday) >= count($streak) ? $lostToday : $streak;
            $lost = [];
            $orders = 0;
            $cancelled = 0;
            $oldest = $now;
            foreach ($who as $id => $p) {
                $orders += count($p['orders']);
                foreach ($p['orders'] as $o) {
                    if ($o['status'] === 'wc-cancelled') $cancelled++;
                    $oldest = min($oldest, (int) strtotime($o['created'] . ' UTC'));
                }
                // Paid another way in the end: the method is broken, the sale is not lost.
                if (isset($paidAnywhere[$id])) continue;
                $o = $p['orders'][0];
                $lost[(string) $o['currency']] = ($lost[(string) $o['currency']] ?? 0) + (float) $o['total'];
            }
            $first = reset($who);
            $out[$m] = [
                'title' => wp_strip_all_tags((string) $first['orders'][0]['title']) ?: $m,
                'people' => count($who), 'orders' => $orders, 'cancelled' => $cancelled,
                'hours' => max(1, (int) ceil(($now - $oldest) / HOUR_IN_SECONDS)), 'lost' => $lost,
            ];
        }
        return $out;
    }

    /** The health row, or null when nobody paid online in three days: nothing to say either way. */
    public static function stuck_row(): ?array
    {
        $s = self::stuck();
        if (!$s['seen']) return null;
        $row = ['key' => 'stuck', 'icon' => 'card', 'label' => __('Payments completing', 'magesentinel-monitor')];
        if (!$s['methods']) return $row + ['state' => 'good', 'summary' => __('Shoppers who reach online payment get through it as usual.', 'magesentinel-monitor')];
        $parts = [];
        foreach ($s['methods'] as $m) {
            $money = [];
            foreach ($m['lost'] as $cur => $sum) $money[] = self::money($sum, (string) $cur);
            $parts[] = sprintf(/* translators: %1$s: payment method, %2$d: number of shoppers, %3$d: hours */ __('%1$s: %2$d shoppers reached payment in the last %3$d hours and did not get through', 'magesentinel-monitor'), $m['title'], $m['people'], $m['hours'])
                . ($money ? ' (' . implode(' + ', $money) . ')' : '')
                . ($m['cancelled'] ? ', ' . sprintf(/* translators: %d: number of orders */ _n('%d order was cancelled as unpaid', '%d orders were cancelled as unpaid', $m['cancelled'], 'magesentinel-monitor'), $m['cancelled']) : '') . '.';
        }
        return $row + [
            'state' => 'bad',
            'summary' => implode(' ', $parts) . ' ' . __('Look in the payment provider\'s own panel: if it took the money, its notification is not reaching the store; if not, its payment page may be failing.', 'magesentinel-monitor'),
            'link' => admin_url('admin.php?page=wc-orders'),
        ];
    }
}
