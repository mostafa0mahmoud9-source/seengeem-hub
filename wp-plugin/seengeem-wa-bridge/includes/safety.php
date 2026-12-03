<?php
/**
 * 2.10.0 — حماية الأرقام والمتابعة:
 * صحة الرقم، حجب الأرقام الوهمية، تنبيهات واتساب للمدير، تقرير يومي، تصنيف الردود والرد عليها،
 * معاينة القوالب، تقرير الأثر، الإرسال المجدول، وتصدير CSV.
 */
if (!defined('ABSPATH')) { exit; }


/* ───────── منطق الطابور (2.10.1): أولوية بالأهمية + صلاحية + ضغط عكسي ───────── */
/** 3 = حرجة (تجديد/اشتراك/تصوير)، 2 = متابعة مهمة، 1 = متابعة عامة، 0 = تفاعل/تشجيع (أقلها أهمية) */
function sgb_rule_tier($rk) {
    $rk = (string) $rk;
    if (in_array($rk, array('success', 'renew_7', 'renew_2', 'expired', 'lead_welcome', 'lead_help', 'lead_offer', 'shoot_24', 'shoot_2', 'teacher_late'), true)) { return 3; }
    if (strpos($rk, 'jr_') === 0 || strpos($rk, 'tch_') === 0 || in_array($rk, array('quiz_due', 'low_score', 'parent_followup'), true)) { return 2; }
    if (strpos($rk, 'eng_') === 0 || in_array($rk, array('motivation', 'weekly', 'winback', 'inactive', 'unwatched', 'incomplete'), true)) { return strpos($rk, 'eng_') === 0 || $rk === 'motivation' ? 0 : 1; }
    return 1;
}
/** مدة صلاحية الرسالة الآلية في الطابور بالساعات (بعدها تتلغي لأنها فقدت معناها) */
function sgb_rule_ttl_hours($rk) {
    $rk = (string) $rk;
    if ($rk === 'shoot_2') { return 3; }
    if ($rk === 'shoot_24') { return 30; }
    if ($rk === 'renew_2') { return 48; }
    $t = sgb_rule_tier($rk);
    return $t === 3 ? 96 : ($t === 2 ? 96 : ($t === 1 ? 72 : 48));
}
function sgb_rule_exempt($rk) { return in_array((string) $rk, array('manual', 'eng_manual', 'eng_report', 'manager_digest', 'mgr_daily', 'mgr_followup', 'test'), true); }
/** إلغاء الرسائل الآلية اللي استنت أكتر من صلاحيتها */
function sgb_queue_expire() {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    $n = 0;
    foreach ((array) $wpdb->get_results("SELECT id,rule_key,created FROM $t WHERE status IN ('queued','qr_pending') AND rule_key IS NOT NULL AND created < " . (time() - 2 * 3600) . ' LIMIT 1500') as $r) {
        if (sgb_rule_exempt($r->rule_key)) { continue; }
        if (time() - (int) $r->created > sgb_rule_ttl_hours($r->rule_key) * 3600) {
            $wpdb->update($t, array('status' => 'cancelled', 'error' => 'انتهت صلاحيتها (اتأخرت في الطابور ومبقاش لها لازمة)'), array('id' => $r->id));
            $n++;
        }
    }
    return $n;
}
add_action('sgb_cron', function () { if (!get_transient('sgb_exp_run')) { set_transient('sgb_exp_run', 1, 300); sgb_queue_expire(); } }, 41);
/** هل الطابور مزدحم لدرجة نرفض معها الرسائل قليلة الأهمية؟ (أكتر من 3 أيام إرسال) */
function sgb_queue_full($ch) {
    global $wpdb;
    static $c = array();
    if (!isset($c[$ch])) { $c[$ch] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sgb_outbox WHERE channel=%s AND status IN ('queued','qr_pending')", $ch)); }
    return $c[$ch] >= 3 * max(20, sgb_qr_cap($ch));
}

/* ───────── أرقام وهمية / غير صالحة ───────── */
function sgb_phone_fake($p) {
    $p = (string) $p;
    if ($p === '' || !ctype_digit($p)) { return true; }
    if (strpos($p, '20') === 0) {
        if (!preg_match('/^20(10|11|12|15)\d{8}$/', $p)) { return true; }
        $sub = substr($p, 4);
    } else {
        if (strlen($p) < 9 || strlen($p) > 15) { return true; }
        $sub = substr($p, -8);
    }
    return (bool) preg_match('/(\d)\1{6,}/', $sub);   // 7 أرقام متطابقة متتالية (مثل 201000000002)
}

/* ───────── التنبيهات للمدير على واتساب ───────── */
function sgb_alert_phone() {
    $d = (array) get_option('sgb_digest', array());
    if (!empty($d['phone'])) { return sgb_phone($d['phone']); }
    if (function_exists('sgb_tm_cfg')) { $c = sgb_tm_cfg(); if (!empty($c['manager_phone'])) { return sgb_phone($c['manager_phone']); } }
    return '';
}
/** يرسل تنبيهًا (مرة كل 6 ساعات لنفس المفتاح) من الرقم الأسلم المتاح. */
function sgb_alert($key, $text, $bad_ch = '') {
    $ph = sgb_alert_phone();
    if (!$ph) { return false; }
    $tk = 'sgb_al_' . md5($key);
    if (get_transient($tk)) { return false; }
    set_transient($tk, 1, 6 * 3600);
    $ch = ($bad_ch === 'staff') ? 'students' : 'staff';
    if (function_exists('sgb_desktop_alive') && !sgb_desktop_alive($ch)) { $ch = ($ch === 'staff') ? 'students' : 'staff'; }
    $r = sgb_enqueue($ch, $ph, "⚠️ تنبيه من مساعد سين جيم\n" . $text, array('rule' => 'manager_digest', 'priority' => 6, 'no_vary' => 1, 'allow_repeat' => 1));
    return !is_wp_error($r);
}

/* ───────── صحة الرقم ───────── */
function sgb_health() {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    $ok = "'sent','delivered','read'";
    $midnight = (new DateTime('today', sgb_tz()))->getTimestamp();
    $gw = (array) get_option('sgb_gw', array());
    $gm = (array) get_option('sgb_gw_m', array());
    $labels = array('students' => 'رقم الطلاب وأولياء الأمور', 'staff' => 'رقم المدرسين والمتابعة');
    $out = array();
    foreach (array('students', 'staff') as $ch) {
        $hour = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE channel=%s AND ((sent_at>=%d AND status IN ($ok)) OR (status='sending' AND next_try>=%d))", $ch, time() - 3600, time() - 3600));
        $day = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE channel=%s AND sent_at>=%d AND status IN ($ok)", $ch, $midnight));
        $newT = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM (SELECT to_phone, MIN(sent_at) m FROM $t WHERE channel=%s AND sent_at IS NOT NULL AND status IN ($ok) GROUP BY to_phone HAVING m>=%d) x", $ch, $midnight));
        $last = $wpdb->get_col($wpdb->prepare("SELECT status FROM $t WHERE channel=%s AND status IN ($ok,'failed') AND (error IS NULL OR error NOT LIKE %s) ORDER BY id DESC LIMIT 30", $ch, '%غير مسجل%'));
        $bad = 0; foreach ($last as $s) { if ($s === 'failed') { $bad++; } }
        $rate = $last ? round($bad * 100 / count($last)) : 0;
        $queue = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE channel=%s AND status IN ('queued','qr_pending')", $ch));
        $dcap = sgb_qr_cap($ch); $hcap = sgb_hour_cap($ch); $ncap = sgb_new_cap($ch);
        $perday = max(1, min($dcap, $hcap * 10));
        $eta = $queue ? (int) ceil(($queue - max(0, $dcap - $day)) / $perday) + ($day < $dcap ? 0 : 1) : 0;
        $eta = max(0, $queue ? max(1, $eta) : 0);
        $age = sgb_safe_age($ch);
        $st = isset($gw[$ch]['state']) ? $gw[$ch]['state'] : 'idle';
        $mst = isset($gm[$ch]['state']) ? $gm[$ch]['state'] : 'idle';
        $mts = isset($gm[$ch]['ts']) ? (int) $gm[$ch]['ts'] : 0;
        $warn = array();
        $lg = (array) get_option('sgb_lib', array());
        if (isset($lg[$ch]) && (int) $lg[$ch][0] < 7 && time() - (int) $lg[$ch][1] < 3600) { $warn[] = 'مكتبة واتساب في البرنامج قديمة (' . ($lg[$ch][0] ?: 'غير معروفة') . ') والإرسال متوقف لحد ما يتثبت تحديث البرنامج (2.11.0). الرسائل بتستنى في الطابور.'; }
        if ($st !== 'ready' && $mst !== 'ready') { $warn[] = 'الرقم غير متصل لا على الكمبيوتر ولا على الموبايل — لا يمكن الإرسال.'; }
        elseif ($st !== 'ready') { $warn[] = 'الكمبيوتر غير متصل بهذا الرقم' . ($mst === 'ready' ? '، والموبايل هو اللي هيرسل.' : '.'); }
        if ($rate >= 20) { $warn[] = 'نسبة الفشل مرتفعة (' . $rate . '%) — راجع الأرقام قبل ما الرقم يتأثر.'; }
        if ($hour >= $hcap) { $warn[] = 'وصلنا لحد الساعة، الرسائل بتستنى الساعة الجاية.'; }
        if ($day >= $dcap) { $warn[] = 'وصلنا للحد اليومي، باقي الرسائل بكرة.'; }
        $level = (($st !== 'ready' && $mst !== 'ready') || (isset($lg[$ch]) && (int) $lg[$ch][0] < 7 && time() - (int) $lg[$ch][1] < 3600)) ? 'bad' : ($rate >= 20 ? 'warn' : 'ok');
        $out[$ch] = array('label' => $labels[$ch], 'level' => $level, 'age_days' => round($age, 1), 'hour' => array($hour, $hcap), 'day' => array($day, $dcap), 'new' => array($newT, $ncap),
            'rcpt' => sgb_rcpt_stats($ch), 'fail_rate' => $rate, 'queue' => $queue, 'eta_days' => $eta, 'desktop' => $st, 'mobile' => $mst, 'mobile_age_min' => $mts ? (int) round((time() - $mts) / 60) : null, 'warnings' => $warn);
    }
    return $out;
}

/* ───────── ملاحظة/مراقبة كل 10 دقائق + تقرير يومي + المجدول ───────── */
add_action('sgb_cron', function () {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    // 1) لا أحد يرسل ورسائل مستنية
    if (!get_transient('sgb_wd_run')) {
        set_transient('sgb_wd_run', 1, 600);
        foreach (array('students', 'staff') as $ch) {
            $q = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE channel=%s AND status IN ('queued','qr_pending')", $ch));
            if ($q < 1 || sgb_in_quiet_hours() || sgb_paused_info()) { continue; }
            $gm = (array) get_option('sgb_gw_m', array());
            $mok = isset($gm[$ch]['state']) && $gm[$ch]['state'] === 'ready' && (time() - (int) $gm[$ch]['ts']) < 900;
            if (!sgb_desktop_alive($ch) && !$mok) {
                $hrs = (int) $wpdb->get_var($wpdb->prepare("SELECT (UNIX_TIMESTAMP()-MIN(created))/3600 FROM $t WHERE channel=%s AND status IN ('queued','qr_pending')", $ch));
                if ($hrs >= 1) { sgb_alert('stall:' . $ch, ($ch === 'students' ? 'رقم الطلاب' : 'رقم المدرسين') . ': فيه ' . $q . ' رسالة مستنية والإرسال متوقف (الكمبيوتر والموبايل غير جاهزين). افتح برنامج الكمبيوتر أو التطبيق.', $ch); }
            }
        }
    }
    // 2) تقرير يومي للمدير بعد 9 م بتوقيت القاهرة
    if ((int) sgb_cairo('G') >= 20 && !sgb_in_quiet_hours() && get_option('sgb_dayrep_last') !== sgb_cairo('Y-m-d') && sgb_alert_phone() && get_option('sgb_dayrep', 1)) {
        update_option('sgb_dayrep_last', sgb_cairo('Y-m-d'), false);
        sgb_daily_report();
    }
    // 3) تنفيذ الإرسال المجدول على دفعات صغيرة
    sgb_sched_tick();
}, 40);

function sgb_daily_report() {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    $ph = sgb_alert_phone();
    if (!$ph) { return false; }
    $midnight = (new DateTime('today', sgb_tz()))->getTimestamp();
    $okq = "status IN ('sent','delivered','read')";
    $s = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE sent_at>=%d AND $okq", $midnight));
    $f = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE created>=%d AND status='failed'", $midnight));
    $r = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sgb_incoming WHERE created>=%d", $midnight));
    $h = sgb_health();
    $L = array('📊 تقرير اليوم — مساعد سين جيم', 'أُرسلت: ' . $s . ' · فشلت: ' . $f . ' · ردود وصلت: ' . $r);
    foreach ($h as $ch => $x) {
        $L[] = '• ' . $x['label'] . ': ' . ($x['level'] === 'ok' ? 'سليم ✅' : ($x['level'] === 'warn' ? 'تحذير ⚠️' : 'متوقف ❌')) . ' — منتظر ' . $x['queue'] . ($x['queue'] ? ' (تقريبًا ' . $x['eta_days'] . ' يوم)' : '');
        foreach ($x['warnings'] as $w) { $L[] = '   - ' . $w; }
    }
    $ch = sgb_desktop_alive('staff') ? 'staff' : (sgb_desktop_alive('students') ? 'students' : 'staff');
    $res = sgb_enqueue($ch, $ph, implode("\n", $L), array('rule' => 'manager_digest', 'priority' => 5, 'no_vary' => 1, 'allow_repeat' => 1, 'dedupe' => 'dayrep:' . sgb_cairo('Y-m-d'), 'dedupe_hours' => 20));
    return !is_wp_error($res);
}

/* ───────── تصنيف الردود ───────── */
function sgb_reply_kind($body) {
    $b = (string) $body;
    if (preg_match('/(إيقاف|ايقاف|وقف|توقف|الغاء|إلغاء|لا ترسل|بلاش رسائل|stop|unsubscribe)/iu', $b)) { return 'stop'; }
    if (preg_match('/(شكوى|شكوي|مشكلة|مشكله|سيء|وحش|مش شغال|ما وصل|متأخر|زعلان|غلط)/iu', $b)) { return 'complaint'; }
    if (preg_match('/^\s*(شكرا|شكراً|متشكر|تمام|ok|اوكي|أوكي|👍|❤️|🌷|جزاكم)/iu', $b)) { return 'ack'; }
    return 'question';
}

/* ───────── الإرسال المجدول ───────── */
function sgb_sched_get() { $s = get_option('sgb_sched', array()); return is_array($s) ? $s : array(); }
function sgb_sched_tick() {
    $jobs = sgb_sched_get(); $changed = false; $budget = 120;
    foreach ($jobs as &$j) {
        if ($budget <= 0) { break; }
        if (!empty($j['done']) || (int) $j['when'] > time()) { continue; }
        if (!function_exists('sgb_eng_recipients') || !function_exists('sgb_eng_fill')) { continue; }
        $rec = sgb_eng_recipients((array) $j['auds'], (array) $j['grades']);
        $off = isset($j['offset']) ? (int) $j['offset'] : 0;
        $slice = array_slice($rec, $off, $budget);
        foreach ($slice as $r) {
            $txt = sgb_eng_fill(sgb_eng_spin((string) $j['text']), $r);
            $res = sgb_enqueue($r['ch'], $r['phone'], $txt, array('rule' => 'eng_manual', 'dedupe' => 'sched:' . $j['id'] . ':' . $r['phone'], 'dedupe_hours' => 24 * 30, 'priority' => -5));
            if (!is_wp_error($res)) { $j['queued'] = (int) (isset($j['queued']) ? $j['queued'] : 0) + 1; }
        }
        $budget -= count($slice);
        $j['offset'] = $off + count($slice);
        if ($j['offset'] >= count($rec)) { $j['done'] = time(); }
        $changed = true;
    }
    unset($j);
    if ($changed) { update_option('sgb_sched', $jobs, false); }
}

/* ───────── تصدير CSV ───────── */
function sgb_export_csv($p) {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    $w = array(function_exists('sgb_aud_where') ? sgb_aud_where(isset($p['aud']) ? (string) $p['aud'] : 'all') : '1=1'); $a = array();
    $grp = array('wait' => "'queued','sending','qr_pending'", 'sent' => "'sent'", 'ok' => "'delivered','read'", 'bad' => "'failed'", 'skip' => "'cancelled'", 'done' => "'sent','delivered','read'");
    $f = isset($p['f']) ? (string) $p['f'] : '';
    if (isset($grp[$f])) { $w[] = 'status IN (' . $grp[$f] . ')'; }
    if (!empty($p['rule'])) { $w[] = 'rule_key=%s'; $a[] = sanitize_key($p['rule']); }
    if (!empty($p['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['from'])) { $w[] = 'created>=%d'; $a[] = (new DateTime($p['from'] . ' 00:00:00', sgb_tz()))->getTimestamp(); }
    if (!empty($p['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['to'])) { $w[] = 'created<=%d'; $a[] = (new DateTime($p['to'] . ' 23:59:59', sgb_tz()))->getTimestamp(); }
    $sql = "SELECT id,channel,to_phone,rule_key,status,created,sent_at,error,body FROM $t WHERE " . implode(' AND ', $w) . ' ORDER BY id DESC LIMIT 5000';
    $rows = (array) $wpdb->get_results($a ? $wpdb->prepare($sql, $a) : $sql, ARRAY_A);
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, array('id', 'القناة', 'الرقم', 'النوع', 'الحالة', 'وقت الإنشاء', 'وقت الإرسال', 'الخطأ', 'النص'));
    foreach ($rows as $r) {
        fputcsv($fh, array($r['id'], $r['channel'] === 'staff' ? 'مدرسين' : 'طلاب/أولياء', $r['to_phone'], $r['rule_key'] ? sgb_rule_label($r['rule_key']) : 'يدوية', $r['status'], sgb_cairo('Y-m-d H:i', (int) $r['created']), $r['sent_at'] ? sgb_cairo('Y-m-d H:i', (int) $r['sent_at']) : '', $r['error'], $r['body']));
    }
    rewind($fh); $csv = stream_get_contents($fh); fclose($fh);
    return "\xEF\xBB\xBF" . $csv;
}
add_action('admin_post_sgb_export', function () {
    if (!current_user_can('manage_options')) { wp_die('غير مسموح'); }
    $csv = sgb_export_csv($_GET);
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="messages-' . sgb_cairo('Y-m-d') . '.csv"');
    echo $csv; exit;
});

/* ───────── REST ───────── */
add_action('rest_api_init', function () {
    $ns = 'sgb/v1';
    register_rest_route($ns, '/health', array('methods' => 'GET', 'permission_callback' => 'sgb_auth', 'callback' => function () {
        return array('health' => sgb_health(), 'dayrep' => (int) get_option('sgb_dayrep', 1), 'alert_phone' => sgb_alert_phone() ? 1 : 0);
    }));
    register_rest_route($ns, '/dayrep', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        if ($req->get_param('on') !== null) { update_option('sgb_dayrep', (int) (bool) $req->get_param('on'), false); }
        if ($req->get_param('now')) { $ok = sgb_daily_report(); return array('ok' => (bool) $ok); }
        return array('ok' => true);
    }));
    register_rest_route($ns, '/reply', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        global $wpdb;
        $p = sgb_phone((string) $req->get_param('phone'));
        $body = sanitize_textarea_field(wp_unslash((string) $req->get_param('body')));
        if (!$p || trim($body) === '') { return new WP_Error('bad', 'اكتب الرقم والنص', array('status' => 400)); }
        $ch = $wpdb->get_var($wpdb->prepare("SELECT channel FROM {$wpdb->prefix}sgb_incoming WHERE from_phone=%s ORDER BY id DESC LIMIT 1", $p));
        $r = sgb_enqueue($ch === 'staff' ? 'staff' : 'students', $p, $body, array('rule' => 'manual', 'allow_repeat' => 1, 'no_vary' => 1, 'priority' => 5));
        if (is_wp_error($r)) { return new WP_Error('err', $r->get_error_message(), array('status' => 400)); }
        return array('ok' => true, 'id' => (int) $r);
    }));
    register_rest_route($ns, '/rule-preview', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        $text = sanitize_textarea_field(wp_unslash((string) $req->get_param('text')));
        $vars = array('name' => 'مستر أحمد', 'child' => 'يوسف', 'parent' => 'أستاذ محمد', 'days' => '7', 'count' => '3', 'courses' => 'الرياضيات', 'hours' => '5', 'lines' => '...');
        $out = array();
        foreach (array('201011111111', '201122222222', '201233333333') as $i => $ph) {
            $x = sgb_render($text, $vars);
            if (function_exists('sgb_eng_spin')) { $x = sgb_eng_spin($x); }
            $out[] = sgb_vary($x, $ph, 'preview_rule');
        }
        return array('samples' => $out);
    }));
    register_rest_route($ns, '/impact', array('methods' => 'GET', 'permission_callback' => 'sgb_auth', 'callback' => function () {
        global $wpdb;
        $t = $wpdb->prefix . 'sgb_outbox'; $i = $wpdb->prefix . 'sgb_incoming';
        $since = time() - 30 * 86400;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT o.rule_key rk, COUNT(*) n, SUM(EXISTS(SELECT 1 FROM $i x WHERE x.from_phone=o.to_phone AND x.created>o.sent_at AND x.created<o.sent_at+259200)) r
             FROM $t o WHERE o.sent_at>=%d AND o.status IN ('sent','delivered','read') AND o.rule_key IS NOT NULL AND o.rule_key NOT IN ('manager_digest','test') GROUP BY o.rule_key ORDER BY n DESC LIMIT 40", $since), ARRAY_A);
        $out = array();
        foreach ($rows as $r) { $n = (int) $r['n']; $re = (int) $r['r']; $out[] = array('rule' => $r['rk'], 'label' => sgb_rule_label($r['rk']), 'sent' => $n, 'replied' => $re, 'pct' => $n ? round($re * 100 / $n) : 0); }
        return array('impact' => $out, 'days' => 30);
    }));
    register_rest_route($ns, '/sched', array('methods' => 'GET', 'permission_callback' => 'sgb_auth', 'callback' => function () {
        $o = array();
        foreach (array_reverse(sgb_sched_get()) as $j) { $o[] = array('id' => $j['id'], 'when' => $j['when'], 'text' => mb_substr($j['text'], 0, 160), 'auds' => $j['auds'], 'grades' => $j['grades'], 'done' => !empty($j['done']), 'queued' => isset($j['queued']) ? (int) $j['queued'] : 0); }
        return array('jobs' => array_slice($o, 0, 30), 'grades' => function_exists('sgb_eng_grades') ? sgb_eng_grades() : array());
    }));
    register_rest_route($ns, '/sched', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        $text = sanitize_textarea_field(wp_unslash((string) $req->get_param('text')));
        $auds = array_values(array_intersect((array) $req->get_param('auds'), array('students', 'parents', 'teachers', 'employees')));
        $grades = array_values(array_filter(array_map('sanitize_text_field', (array) $req->get_param('grades'))));
        $w = (string) $req->get_param('when');
        $when = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $w) ? (new DateTime(str_replace('T', ' ', $w) . ':00', sgb_tz()))->getTimestamp() : time();
        if (trim($text) === '' || !$auds) { return new WP_Error('bad', 'اكتب النص واختار الفئة', array('status' => 400)); }
        $jobs = sgb_sched_get();
        $jobs[] = array('id' => substr(md5(uniqid('', true)), 0, 10), 'when' => $when, 'text' => $text, 'auds' => $auds, 'grades' => $grades, 'offset' => 0, 'queued' => 0, 'created' => time());
        update_option('sgb_sched', array_slice($jobs, -60), false);
        return array('ok' => true);
    }));
    register_rest_route($ns, '/sched-del', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        $id = sanitize_key((string) $req->get_param('id'));
        update_option('sgb_sched', array_values(array_filter(sgb_sched_get(), function ($j) use ($id) { return $j['id'] !== $id; })), false);
        return array('ok' => true);
    }));
    register_rest_route($ns, '/outbox-export', array('methods' => 'GET', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        return array('csv' => sgb_export_csv($req->get_params()));
    }));
});


/** 2.10.3: مسح كل الرسائل المنتظرة (لا يمسّ ما أُرسل ولا ما هو «جاري الإرسال»). الرسائل الملغاة لا تعود تلقائيًا (نفس مفتاح منع التكرار). */
function sgb_queue_clear($reason = 'أُلغيت: إعادة ضبط الطابور') {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    return (int) $wpdb->query($wpdb->prepare("UPDATE $t SET status='cancelled', error=%s WHERE status IN ('queued','qr_pending')", $reason));
}
add_action('init', function () {
    if (get_option('sgb_qreset_2103')) { return; }
    update_option('sgb_qreset_2103', sgb_queue_clear('أُلغيت: إعادة بدء نظيفة بعد تحديث الإرسال الآمن'), false);
});
add_action('rest_api_init', function () {
    register_rest_route('sgb/v1', '/queue-clear', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function () {
        return array('ok' => true, 'cancelled' => sgb_queue_clear('أُلغيت يدويًا: مسح الطابور'));
    }));
});


/** 2.10.4: حذف الملغاة «المكررة» نهائيًا (الأصل المُرسل يحميها من التكرار). تُشغَّل كل ساعة ويدويًا من زر التنظيف. */
function sgb_purge_dupes() {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    return (int) $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE status='cancelled' AND error LIKE %s AND created<%d", 'مكررة%', time() - 3600));
}
add_action('init', function () {
    if (get_transient('sgb_purge_h')) { return; }
    set_transient('sgb_purge_h', 1, 3600);
    sgb_purge_dupes();
});
add_action('rest_api_init', function () {
    register_rest_route('sgb/v1', '/purge-cancelled', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function () {
        return array('ok' => true, 'deleted' => sgb_purge_dupes());
    }));
});


/** 2.10.7: فهارس على رقم المستلم والإرسال (مرة واحدة) — كانت استعلامات السحب تفحص الجدول كله فتُثقل الموقع. */
add_action('init', function () {
    if (get_option('sgb_idx_2107')) { return; }
    update_option('sgb_idx_2107', time(), false);
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    $have = array();
    foreach ((array) $wpdb->get_results("SHOW INDEX FROM $t") as $r) { $have[$r->Key_name] = 1; }
    if (empty($have['ph'])) { $wpdb->query("ALTER TABLE $t ADD INDEX ph (to_phone, status)"); }
    if (empty($have['sa'])) { $wpdb->query("ALTER TABLE $t ADD INDEX sa (channel, sent_at)"); }
});
