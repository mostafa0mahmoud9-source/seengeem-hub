<?php
/**
 * إضافات الإصدار 2.3: حماية الرقم (تسخين + إيقاف تلقائي)، حالة بوابة QR، ملخص الإدارة الأسبوعي،
 * تقرير تأخير المدرسين، ونسخ احتياطي يومي.
 */
if (!defined('ABSPATH')) { exit; }

/* ───────── حماية الرقم ───────── */

/** مراحل الحد اليومي لكل خط حسب عمره (أول إرسال ناجح عليه). */
function sgb_qr_first($ch) {
    $f = get_option('sgb_qr_first', array());
    if (!is_array($f)) { $f = array('students' => (int) $f, 'staff' => (int) $f); } // ترحيل من النسخة السابقة
    return isset($f[$ch]) ? (int) $f[$ch] : 0;
}
function sgb_qr_cap($ch = 'students') {
    $s = sgb_settings();
    $max = (int) $s['daily_cap'];
    if (!get_option('sgb_warmup', 1)) { return $max; }
    $first = sgb_qr_first($ch);
    $days = $first ? (time() - $first) / 86400 : 0;
    $cap = $days < 7 ? 15 : ($days < 14 ? 25 : ($days < 30 ? 40 : 60));   // 2.10.8: تخفيف إضافي   // 2.9.11: سقف يومي هادئ لحماية الرقم
    return min($max, $cap);
}

function sgb_paused_info() {
    $p = get_option('sgb_pause', array());
    if (is_array($p) && !empty($p['until']) && (int) $p['until'] > time()) { return $p; }
    return null;
}

/** سحب الرسائل بواسطة بوابة QR (برنامج الكمبيوتر). */
/** عقد التشغيل: جهاز كمبيوتر واحد فقط نشط لكل رقم، والباقي احتياطي (يمنع التعارض لو ثبّتت البرنامج على أكثر من جهاز). */
function sgb_lease($ch, $inst, $host = '', $force = false) {
    $inst = preg_replace('/[^a-zA-Z0-9-]/', '', (string) $inst);
    if ($inst === '') { return array(true, ''); } // نسخ قديمة بدون معرّف
    $L = (array) get_option('sgb_lease', array());
    $c = isset($L[$ch]) ? (array) $L[$ch] : array();
    $fresh = !empty($c['ts']) && (time() - (int) $c['ts']) < 180;
    if (!$fresh || empty($c['inst']) || $c['inst'] === $inst || $force) {
        $L[$ch] = array('inst' => $inst, 'host' => $host !== '' ? sanitize_text_field($host) : (isset($c['host']) && $c['inst'] === $inst ? $c['host'] : ''), 'ts' => time());
        update_option('sgb_lease', $L, false);
        return array(true, '');
    }
    return array(false, isset($c['host']) ? (string) $c['host'] : '');
}
/** هل الكمبيوتر كان «جاهز» خلال آخر 4 دقائق؟ (لو لا، الموبايل يرسل بدله) */
function sgb_desktop_alive($ch) {
    $g = (array) get_option('sgb_gw', array());
    $g = isset($g[$ch]) ? (array) $g[$ch] : array();
    $r = !empty($g['ready_ts']) ? (int) $g['ready_ts'] : ((isset($g['state']) && $g['state'] === 'ready' && !empty($g['ts'])) ? (int) $g['ts'] : 0);
    return $r > 0 && (time() - $r) < 240;   // الكمبيوتر يبلّغ كل دقيقة؛ لو غاب 4 دقائق يتولى الموبايل الإرسال
}
/** رقم المدرسين/الموظفين الحاليين فقط، ومن لهم استثناء من الإرسال. (من حُذف من المنصة أو استُثني لا تصله أي رسالة آلية) */
function sgb_staff_map() {
    static $m = null;
    if ($m !== null) { return $m; }
    $c = get_transient('sgb_staffmap');
    if (is_array($c)) { $m = $c; return $m; }
    $m = array('ok' => array(), 'excl' => array());
    if (!function_exists('sgb_eng_roles') || !function_exists('sgb_eng_user_phone')) { $m = false; return $m; }
    $X = (array) get_option('sgb_tm_excl', array());
    foreach (array('teachers', 'employees') as $a) {
        foreach (get_users(array('role__in' => sgb_eng_roles($a), 'fields' => 'all', 'number' => 3000)) as $u) {
            $ph = sgb_eng_user_phone($u->ID, $u);
            if (!$ph) { continue; }
            if (!empty($X[$u->ID])) { $m['excl'][$ph] = 1; } else { $m['ok'][$ph] = 1; }
        }
    }
    set_transient('sgb_staffmap', $m, 300);
    return $m;
}
/** تفريغ الكاش فور حذف/تعديل مستخدم أو تغيير الاستثناءات */
function sgb_staff_map_flush() { delete_transient('sgb_staffmap'); delete_transient('sgb_ptail'); }
add_action('delete_user', 'sgb_staff_map_flush');
add_action('profile_update', 'sgb_staff_map_flush');
add_action('user_register', 'sgb_staff_map_flush');
add_action('set_user_role', 'sgb_staff_map_flush');
add_action('update_option_sgb_tm_excl', 'sgb_staff_map_flush');
add_action('update_option_sgb_tm_phones', 'sgb_staff_map_flush');
/** سبب منع رسالة آلية لرقم على قناة المدرسين، أو '' لو مسموح. */
function sgb_staff_block_reason($phone, $rk) {
    if (in_array((string) $rk, array('manual', 'eng_manual', 'eng_report', 'manager_digest', 'mgr_daily', 'mgr_followup', 'test'), true)) { return ''; }
    $m = sgb_staff_map();
    if (!$m) { return ''; }
    if (isset($m['excl'][$phone])) { return 'مدرس/موظف مستثنى من الإرسال'; }
    if (!isset($m['ok'][$phone])) { return 'ليس مدرسًا/موظفًا حاليًا في المنصة'; }
    return '';
}
/** عمر الخط بالأيام (يبدأ من أول إرسال ناجح بعد آخر إعادة ضبط للأمان) */
function sgb_safe_age($ch) { $f = sgb_qr_first($ch); return $f ? (time() - $f) / 86400 : 0; }
function sgb_hour_cap($ch) { $a = sgb_safe_age($ch); return $a < 7 ? 3 : ($a < 14 ? 4 : ($a < 30 ? 6 : 8)); }
function sgb_new_cap($ch) { $a = sgb_safe_age($ch); return $a < 7 ? 4 : ($a < 14 ? 6 : ($a < 30 ? 10 : 14)); }
/** 2.10.8: وضع التخفيف — رسائل التشجيع والمتابعة العامة والتذكيرات التسويقية لا تُرسل (تبقى منتظرة وتنتهي صلاحيتها). يُلغى بالخيار sgb_light=0. */
function sgb_rule_light_skip($rk) {
    if (get_option('sgb_light', '1') === '0') { return false; }
    $rk = (string) $rk;
    if (in_array($rk, array('eng_manual', 'eng_report'), true)) { return false; }
    if (strpos($rk, 'eng_') === 0 || strpos($rk, 'jr_o1r_') === 0 || strpos($rk, 'jr_o2r_') === 0) { return true; }
    return in_array($rk, array('motivation', 'weekly', 'winback', 'inactive', 'unwatched', 'incomplete'), true);
}
/** هل بيننا وبين الرقم تعامل سابق؟ (رسالة وصلت له، أو رد علينا) */
function sgb_known_contact($phone) {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox'; $i = $wpdb->prefix . 'sgb_incoming';
    if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE to_phone=%s AND sent_at IS NOT NULL AND status IN ('sent','delivered','read') LIMIT 1", $phone))) { return true; }
    return (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM $i WHERE from_phone=%s LIMIT 1", $phone));
}
/** إعادة ضبط واحدة: بعد تقييد الحساب نبدأ تسخين جديد وبطيء لكل رقم */
add_action('init', function () {
    if (get_option('sgb_safe_v2')) { return; }
    update_option('sgb_qr_first', array('students' => time(), 'staff' => time()), false);
    update_option('sgb_safe_v2', time(), false);
});

/** 2.10.7: غلاف حماية للسحب — سحب واحد في المرة لكل خط، حد أدنى 10 ثوانٍ بين السحبين، وإيقاف 60 ثانية لو السحب أبطأ من ثانيتين (يحمي الموقع من تراكم الطلبات). */
function sgb_pull($req) {
    $ch = $req->get_param('channel') === 'staff' ? 'staff' : 'students';
    if (get_transient('sgb_pl_slow')) { return array(); }
    if (get_transient('sgb_pl_' . $ch)) { return array(); }
    set_transient('sgb_pl_' . $ch, 1, 10);
    $t0 = microtime(true);
    $out = sgb_pull_inner($req);
    if (microtime(true) - $t0 > 2) { set_transient('sgb_pl_slow', 1, 60); }
    return $out;
}
function sgb_pull_inner($req) {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    $ch = $req->get_param('channel') === 'staff' ? 'staff' : 'students';
    if (sgb_in_quiet_hours()) { return array(); }
    // 2.10.6: الإرسال فقط من مكتبة واتساب 7+ (الإصدار 6 لا يفهم عناوين LID فتظهر الرسائل «في انتظار هذه الرسالة» عند المستلم)
    if ($req->get_param('src') === 'mobile') {
        if (get_option('sgb_mobile_send') !== '1') { return array(); }
    } else {
        $lib = (string) $req->get_param('lib');
        $lg = (array) get_option('sgb_lib', array());
        if (!isset($lg[$ch]) || $lg[$ch][0] !== $lib) { $lg[$ch] = array($lib, time()); update_option('sgb_lib', $lg, false); }
        if ((int) $lib < 7) { return array(); }
    }   // خارج 8ص–9م: لا إرسال إطلاقًا
    if (sgb_paused_info()) { return array(); }
    if (function_exists('sgb_delivery_guard') && sgb_delivery_guard($ch)) { return array(); }
    if ($req->get_param('src') !== 'mobile') { $l = sgb_lease($ch, (string) $req->get_param('inst')); if (!$l[0]) { return array(); } }
    // الموبايل احتياطي: يرسل فقط لو الكمبيوتر غير متصل/جاهز منذ أكثر من 10 دقائق
    if ($req->get_param('src') === 'mobile') {
        $g = (array) get_option('sgb_gw', array());
        $g = isset($g[$ch]) ? (array) $g[$ch] : array();
        if (sgb_desktop_alive($ch)) { return array(); }
    }
    // رسالة سُلِّمت للبرنامج ولم يصل تأكيدها خلال 45 دقيقة: لا نعيدها للطابور أبدًا (قد تكون أُرسلت فعلًا) — نعلّمها «فشلت/غير مؤكدة» منعًا للتكرار
    $wpdb->query($wpdb->prepare("UPDATE $t SET status='failed', error=%s WHERE status='sending' AND channel=%s AND next_try<%d", 'لم يصل تأكيد الإرسال (لم تُعَد تلقائيًا لمنع التكرار)', $ch, time() - 2700));
    if ($ch === 'staff') {   // إلغاء أي رسالة منتظرة لمدرس محذوف أو مستثنى
        foreach ($wpdb->get_results("SELECT id,to_phone,rule_key FROM $t WHERE status IN ('queued','qr_pending') AND channel='staff' LIMIT 300") as $q) {
            $why = sgb_staff_block_reason($q->to_phone, $q->rule_key);
            if ($why !== '') { $wpdb->update($t, array('status' => 'cancelled', 'error' => $why), array('id' => $q->id)); }
        }
    }
    // 2.9.11 إرسال آمن: سقف ساعي + فاصل عشوائي بين الرسائل + رسالة واحدة في كل سحب
    $okst = "'sent','delivered','read'";
    $hourN = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE channel=%s AND ((sent_at>=%d AND status IN ($okst)) OR (status='sending' AND next_try>=%d))", $ch, time() - 3600, time() - 3600));
    if ($hourN >= sgb_hour_cap($ch)) { return array(); }
    $lastTs = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(GREATEST(COALESCE(sent_at,0), IF(status='sending', next_try, 0))) FROM $t WHERE channel=%s AND status IN ($okst,'sending')", $ch));
    if ($lastTs && (time() - $lastTs) < 90 + ($lastTs % 121)) { return array(); }
    $midnight = (new DateTime('today', sgb_tz()))->getTimestamp();
    $newToday = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM (SELECT to_phone, MIN(sent_at) m FROM $t WHERE channel=%s AND sent_at IS NOT NULL AND status IN ($okst) GROUP BY to_phone HAVING m>=%d) x", $ch, $midnight));
    $newLeft = max(0, sgb_new_cap($ch) - $newToday);
    $done = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $t WHERE channel=%s AND ((sent_at>=%d AND status IN ('sent','delivered','read')) OR status='sending')", $ch, $midnight));
    $left = max(0, sgb_qr_cap($ch) - $done);
    $minp = sgb_in_quiet_hours() ? 1 : -1000;   // كانت 0 فتُهمل الرسائل ذات الأولوية السالبة (الجماعية) ولا تُسحب أبدًا
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id,to_phone,body,priority,rule_key FROM $t WHERE status='qr_pending' AND channel=%s AND priority>=%d AND (priority>=2 OR %d>0) ORDER BY priority DESC, id ASC LIMIT 120", $ch, $minp, $left));
    // 2.10.1: ترتيب بالأهمية: الأولوية، ثم نوع الرسالة (حرجة قبل التشجيع)، ثم الأقدم؛ والمعروفين قبل الجدد داخل أول 60
    usort($rows, function ($a, $b) { if ((int) $a->priority !== (int) $b->priority) { return (int) $b->priority - (int) $a->priority; } $ta = sgb_rule_tier($a->rule_key); $tb = sgb_rule_tier($b->rule_key); if ($ta !== $tb) { return $tb - $ta; } return (int) $a->id - (int) $b->id; });
    $rows = array_slice($rows, 0, 20);
    foreach ($rows as $k => $r) { if (sgb_phone_fake($r->to_phone)) { $wpdb->update($t, array('status' => 'cancelled', 'error' => 'رقم وهمي أو غير صالح'), array('id' => $r->id)); unset($rows[$k]); } }
    $kn = array(); foreach ($rows as $r) { $kn[$r->id] = sgb_known_contact($r->to_phone) ? 1 : 0; }
    usort($rows, function ($a, $b) use ($kn) { if ((int) $a->priority !== (int) $b->priority) { return (int) $b->priority - (int) $a->priority; } $ta = sgb_rule_tier($a->rule_key); $tb = sgb_rule_tier($b->rule_key); if ($ta !== $tb) { return $tb - $ta; } if ($kn[$a->id] !== $kn[$b->id]) { return $kn[$b->id] - $kn[$a->id]; } return (int) $a->id - (int) $b->id; });
    $out = array(); $n = 0; $picked = array();
    foreach ($rows as $r) {
        if (count($out) >= 1) { break; }
        if (sgb_rule_light_skip($r->rule_key)) { continue; }
        // رقم واحد = رسالة واحدة في الدفعة، وفاصل 6 ساعات بين الرسائل الآلية لنفس الرقم (الأولوية العالية والرسائل اليدوية مستثناة)
        $rk = (string) $r->rule_key;
        if ((int) $r->priority < 5 && !in_array($rk, array('manual', 'eng_manual', 'eng_report', 'manager_digest', 'mgr_daily', 'mgr_followup', 'test'), true)) {
            if (isset($picked[$r->to_phone])) { continue; }
            $lim = time() - 24 * 3600;
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE to_phone=%s AND id<>%d AND ((status IN ('sent','delivered','read') AND sent_at>%d) OR (status='sending' AND next_try>%d)) AND rule_key IS NOT NULL AND rule_key NOT IN ('manual','eng_manual') LIMIT 1", $r->to_phone, $r->id, $lim, $lim))) { continue; }
        }
        $picked[$r->to_phone] = 1;
        if (!sgb_known_contact($r->to_phone) && $newLeft <= 0 && (int) $r->priority < 5) { continue; }
        if ((int) $r->priority < 2) { if ($n >= $left) { continue; } $n++; }
        // لا نرسل نصًا وصل لنفس الرقم من قبل
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE to_phone=%s AND body=%s AND id<>%d AND status IN ('sent','delivered','read') AND sent_at>%d LIMIT 1", $r->to_phone, $r->body, $r->id, time() - 3 * 86400))) {
            $wpdb->update($t, array('status' => 'cancelled', 'error' => 'مكررة (أُرسلت قبل كده)'), array('id' => $r->id));
            continue;
        }
        // لا نكرر نفس النص لنفس الرقم حتى لو الأولى لسه «جاري الإرسال»
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE to_phone=%s AND body=%s AND id<>%d AND status='sending' LIMIT 1", $r->to_phone, $r->body, $r->id))) {
            $wpdb->update($t, array('status' => 'cancelled', 'error' => 'مكررة (قيد الإرسال)'), array('id' => $r->id));
            continue;
        }
        // حجز ذري: لو سحبها طلب آخر في نفس اللحظة نتجاهلها
        $claimed = $wpdb->query($wpdb->prepare("UPDATE $t SET status='sending', next_try=%d WHERE id=%d AND status='qr_pending'", time(), $r->id));
        if ($claimed !== 1) { continue; }
        $out[] = array('id' => $r->id, 'to_phone' => $r->to_phone, 'body' => $r->body, 'known' => !empty($kn[$r->id]) ? 1 : 0);
    }
    return $out;
}

/** بعد كل تأكيد من البوابة: تسجيل أول إرسال، وإيقاف تلقائي لو ارتفع الفشل. */
function sgb_after_ack($id, $ok, $error) {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    $ch = $wpdb->get_var($wpdb->prepare("SELECT channel FROM $t WHERE id=%d", $id));
    if (!$ch) { return; }
    if ($ok) {
        if (!sgb_qr_first($ch)) {
            $f = get_option('sgb_qr_first', array());
            $f = is_array($f) ? $f : array('students' => (int) $f, 'staff' => (int) $f);
            $f[$ch] = time();
            update_option('sgb_qr_first', $f, false);
        }
        return;
    }
    if (preg_match('/rate-overlimit|forbidden|\b403\b|\b429\b|restrict|blocked|spam|too many|مقيد|حظر/iu', (string) $error)) {
        update_option('sgb_pause', array('until' => time() + 6 * 3600, 'channel' => $ch, 'reason' => 'واتساب أرجع تحذير أو تقييد أثناء الإرسال — توقف تلقائي 6 ساعات لحماية الرقم'), false);
        if (function_exists('sgb_alert')) { sgb_alert('risk:' . $ch, 'واتساب رجّع تحذير/تقييد أثناء الإرسال على ' . ($ch === 'students' ? 'رقم الطلاب' : 'رقم المدرسين') . '. الإرسال وقف تلقائيًا 6 ساعات لحماية الرقم.', $ch); }
        return;
    }
    if (strpos($error, 'غير مسجل') !== false) { return; } // رقم غير موجود على واتساب ليس مؤشر حظر
    $last6 = $wpdb->get_col($wpdb->prepare("SELECT status FROM $t WHERE channel=%s AND status IN ('sent','delivered','read','failed') AND (error IS NULL OR error NOT LIKE %s) ORDER BY id DESC LIMIT 6", $ch, '%غير مسجل%'));
    if (count($last6) >= 6 && count(array_unique($last6)) === 1 && $last6[0] === 'failed') {
        update_option('sgb_pause', array('until' => time() + 2 * 3600, 'channel' => $ch, 'reason' => '6 رسائل فاشلة متتالية — توقف ساعتين للفحص'), false);
        if (function_exists('sgb_alert')) { sgb_alert('fail6:' . $ch, '6 رسائل فشلت ورا بعض على ' . ($ch === 'students' ? 'رقم الطلاب' : 'رقم المدرسين') . ' — الإرسال وقف ساعتين. راجع حالة الرقم.', $ch); }
        return;
    }
    $rows = $wpdb->get_col($wpdb->prepare(
        "SELECT status FROM $t WHERE channel=%s AND status IN ('sent','delivered','read','failed') AND (error IS NULL OR error NOT LIKE %s) ORDER BY id DESC LIMIT 20", $ch, '%غير مسجل%'));
    if (count($rows) >= 10) {
        $bad = count(array_filter($rows, function ($x) { return $x === 'failed'; }));
        if ($bad / count($rows) >= 0.6) {
            update_option('sgb_pause', array('until' => time() + 7200, 'channel' => $ch, 'reason' => 'ارتفعت نسبة فشل الإرسال (' . $bad . ' من آخر ' . count($rows) . ')، تم الإيقاف ساعتين لحماية الرقم'), false);
        }
    }
}

/* ───────── مسارات REST ───────── */
/** ردود الإضافة لا تُخزَّن أبدًا (كاش الموقع/المتصفح كان يعيد ردًا قديمًا فتتكرر الرسائل وتظهر حالة قديمة). */
add_filter('rest_post_dispatch', function ($result, $server, $request) {
    if (strpos((string) $request->get_route(), '/sgb/v1/') === 0) {
        $result->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $result->header('Pragma', 'no-cache');
        $result->header('X-LiteSpeed-Cache-Control', 'no-cache, no-store');
    }
    return $result;
}, 10, 3);
add_action('rest_api_init', function () {
    $ns = 'sgb/v1';
    register_rest_route($ns, '/gw-status', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        $b = (array) $req->get_json_params();
        $ch = (isset($b['channel']) && $b['channel'] === 'staff') ? 'staff' : 'students';
        if (isset($b['src']) && $b['src'] === 'mobile') { // حالة الموبايل منفصلة عن الكمبيوتر
            $gm = (array) get_option('sgb_gw_m', array());
            $gm[$ch] = array('state' => sanitize_key(isset($b['state']) ? $b['state'] : ''), 'phone' => sanitize_text_field(isset($b['phone']) ? $b['phone'] : ''), 'error' => sanitize_text_field(isset($b['error']) ? mb_substr((string) $b['error'], 0, 300) : ''), 'ts' => time());
            update_option('sgb_gw_m', $gm, false);
            return array('ok' => true);
        }
        $l = sgb_lease($ch, isset($b['inst']) ? $b['inst'] : '', isset($b['host']) ? $b['host'] : '', !empty($b['force']));
        if (!$l[0]) { return array('ok' => true, 'standby' => true, 'host' => $l[1]); }
        $gw = (array) get_option('sgb_gw', array());
        $prev_ready = isset($gw[$ch]['ready_ts']) ? (int) $gw[$ch]['ready_ts'] : 0;
        $prev_state = isset($gw[$ch]['state']) ? $gw[$ch]['state'] : '';
        $gw[$ch] = array('state' => sanitize_key(isset($b['state']) ? $b['state'] : ''), 'phone' => sanitize_text_field(isset($b['phone']) ? $b['phone'] : ''), 'ts' => time());
        $gw[$ch]['ready_ts'] = $gw[$ch]['state'] === 'ready' ? time() : $prev_ready;
        update_option('sgb_gw', $gw, false);
        sgb_qr_store($ch, $gw[$ch]['state'], isset($b['qr']) ? $b['qr'] : '');
        if ($prev_state === 'ready' && in_array($gw[$ch]['state'], array('qr', 'error'), true) && function_exists('sgb_alert')) {
            sgb_alert('lost:' . $ch, ($ch === 'students' ? 'رقم الطلاب' : 'رقم المدرسين') . ' اتفصل من واتساب' . ($gw[$ch]['state'] === 'qr' ? ' ويحتاج مسح QR جديد من برنامج الكمبيوتر.' : ' (خطأ في الاتصال).') . ' الإرسال على الرقم ده واقف لحد ما يتربط تاني.', $ch);
        }
        // عمر الخط كما يحدده البرنامج (يضبط مرحلة الحد اليومي)
        if (!empty($b['since']) && (int) $b['since'] > time() - 3650 * 86400 && (int) $b['since'] <= time()) {
            $f = get_option('sgb_qr_first', array());
            $f = is_array($f) ? $f : array('students' => (int) $f, 'staff' => (int) $f);
            if (!isset($f[$ch]) || (int) $f[$ch] !== (int) $b['since']) { $f[$ch] = (int) $b['since']; update_option('sgb_qr_first', $f, false); }
        }
        return array('ok' => true);
    }));
    register_rest_route($ns, '/msg-by-wa', array('methods' => 'GET', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        global $wpdb;
        $t = $wpdb->prefix . 'sgb_outbox';
        $wid = sanitize_text_field((string) $req->get_param('wa_id'));
        if ($wid === '') { return array('ok' => false); }
        $r = $wpdb->get_row($wpdb->prepare("SELECT id,channel,body FROM $t WHERE wa_id=%s", $wid));
        if (!$r) { return array('ok' => false); }
        // طلب المستلم إعادة الإرسال = لم يستطع فك التشفير من أول مرة: نسجّله للمراقبة
        $log = (array) get_option('sgb_retry_log', array());
        $L = isset($log[$r->channel]) ? (array) $log[$r->channel] : array();
        $L[] = array(time(), (int) $r->id);
        $log[$r->channel] = array_slice($L, -300);
        update_option('sgb_retry_log', $log, false);
        return array('ok' => true, 'body' => $r->body);
    }));
    register_rest_route($ns, '/pause', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        $b = (array) $req->get_json_params();
        $h = max(1, min(168, (int) (isset($b['hours']) ? $b['hours'] : 24)));
        update_option('sgb_pause', array('until' => time() + $h * 3600, 'channel' => 'all', 'reason' => 'أوقفت الإرسال يدويًا (' . $h . ' ساعة) — اضغط استئناف عندما تريد'), false);
        return array('ok' => true);
    }));
    register_rest_route($ns, '/ack-status', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        global $wpdb;
        $t = $wpdb->prefix . 'sgb_outbox';
        $b = (array) $req->get_json_params();
        $n = 0; $chs = array();
        foreach ((array) (isset($b['items']) ? $b['items'] : array()) as $it) {
            $wid = isset($it['wa_id']) ? sanitize_text_field($it['wa_id']) : '';
            $st = isset($it['status']) ? $it['status'] : '';
            if ($wid === '' || !in_array($st, array('delivered', 'read'), true)) { continue; }
            $from = $st === 'delivered' ? "'sent'" : "'sent','delivered'";
            $ch = $wpdb->get_var($wpdb->prepare("SELECT channel FROM $t WHERE wa_id=%s", $wid));
            $n += (int) $wpdb->query($wpdb->prepare("UPDATE $t SET status=%s WHERE wa_id=%s AND status IN ($from)", $st, $wid));
            if ($ch) { $chs[$ch] = 1; }
        }
        if ($chs) { $o = (array) get_option('sgb_rcpt_on', array()); foreach ($chs as $c => $v) { $o[$c] = time(); } update_option('sgb_rcpt_on', $o, false); }
        return array('ok' => true, 'n' => $n);
    }));
    register_rest_route($ns, '/resume', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function () {
        delete_option('sgb_pause');
        return array('ok' => true);
    }));
    register_rest_route($ns, '/warmup', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        $b = (array) $req->get_json_params();
        update_option('sgb_warmup', empty($b['on']) ? 0 : 1, false);
        return array('ok' => true, 'cap' => array('students' => sgb_qr_cap('students'), 'staff' => sgb_qr_cap('staff')));
    }));
    register_rest_route($ns, '/digest', array('methods' => 'GET,POST', 'permission_callback' => 'sgb_auth', 'callback' => function ($req) {
        $d = array_replace(array('enabled' => 0, 'phone' => ''), (array) get_option('sgb_digest', array()));
        if ($req->get_method() === 'POST') {
            $b = (array) $req->get_json_params();
            if (isset($b['enabled'])) { $d['enabled'] = $b['enabled'] ? 1 : 0; }
            if (isset($b['phone'])) { $d['phone'] = sgb_phone($b['phone']); }
            update_option('sgb_digest', $d, false);
        }
        return $d;
    }));
    register_rest_route($ns, '/digest-now', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function () {
        $r = sgb_send_digest(true);
        return is_wp_error($r) ? new WP_Error($r->get_error_code(), $r->get_error_message(), array('status' => 400)) : array('ok' => true);
    }));
    register_rest_route($ns, '/backup-now', array('methods' => 'POST', 'permission_callback' => 'sgb_auth', 'callback' => function () {
        return array('ok' => true, 'file' => basename(sgb_backup()));
    }));
});

/* ───────── ملخص الإدارة الأسبوعي ───────── */
/**
 * تنويع النص (2.9.8): لا يُرسل نفس النص الحرفي للجميع. ثابت لكل (رقم + نوع رسالة) حتى لا يتغير بين المحاولات،
 * ومختلف بين الأرقام: تحية افتتاحية متبدلة + خاتمة قصيرة محايدة (أو بدونها) + دعم صيغ {أ|ب} داخل نص القاعدة.
 */
function sgb_vary($body, $phone, $rk) {
    $body = (string) $body;
    if ($body === '' || $rk === '' || strpos($rk, 'eng_') === 0 || in_array($rk, array('manual', 'eng_manual', 'eng_report', 'manager_digest', 'mgr_daily', 'mgr_followup', 'test'), true)) { return $body; }
    if (function_exists('sgb_eng_spin')) { $body = sgb_eng_spin($body); }
    $h = abs(crc32($phone . '|' . $rk));
    // 1) تحية افتتاحية متبدلة
    $open = array('أهلًا', 'مرحبًا', 'أهلًا وسهلًا', 'السلام عليكم');
    if (preg_match('/^(أهلاً|أهلًا|مرحباً|مرحبًا|اهلا|أهلا)(?=[\s،,!.])/u', $body, $m)) {
        $body = preg_replace('/^' . preg_quote($m[1], '/') . '/u', $open[$h % count($open)], $body, 1);
    }
    // 2) خاتمة قصيرة محايدة (أو لا شيء) حسب الرقم
    if (mb_strlen($body) < 700 && mb_strpos($body, 'فريق سين جيم') === false) {
        $close = array('', 'شكرًا 🌷', 'مع تحياتنا — فريق سين جيم', '', 'بالتوفيق 🌸', 'تحياتنا 🌷');
        $c = $close[intdiv($h, 7) % count($close)];
        if ($c !== '') { $body = rtrim($body) . "\n" . $c; }
    }
    return $body;
}
function sgb_rule_label($k) {
    $m = array('success' => 'تهنئة النجاح', 'renew_7' => 'تجديد قبل 7 أيام', 'renew_2' => 'تجديد قبل يومين', 'expired' => 'انتهاء الاشتراك', 'winback' => 'عرض العودة',
        'lead_welcome' => 'ترحيب بالمسجّل', 'lead_help' => 'مساعدة الاشتراك', 'lead_offer' => 'عرض أول اشتراك', 'inactive' => 'غياب', 'unwatched' => 'درس لم يُبدأ',
        'incomplete' => 'درس لم يكتمل', 'quiz_due' => 'امتحان لم يُحل', 'low_score' => 'دعم بعد نتيجة ضعيفة', 'parent_followup' => 'متابعة ولي الأمر', 'weekly' => 'تقرير أسبوعي',
        'shoot_24' => 'تذكير تصوير 24س', 'shoot_2' => 'تذكير تصوير ساعتين', 'teacher_late' => 'تأخير تصوير', 'motivation' => 'تشجيع', 'manual' => 'يدوي');
    if (!isset($m[$k]) && function_exists('sgb_jr_labels')) { $jl = sgb_jr_labels(); if (isset($jl[$k])) { return $jl[$k]; } }
    if (!isset($m[$k]) && function_exists('sgb_eng_labels')) { $el = sgb_eng_labels(); if (isset($el[$k])) { return $el[$k]; } }
    return isset($m[$k]) ? $m[$k] : $k;
}
function sgb_send_digest($force = false) {
    global $wpdb;
    $d = array_replace(array('enabled' => 0, 'phone' => ''), (array) get_option('sgb_digest', array()));
    if (!$force && !$d['enabled']) { return false; }
    if (!$d['phone']) { return new WP_Error('no_phone', 'ضع رقم الإدارة أولًا'); }
    $t = $wpdb->prefix . 'sgb_outbox';
    $since = time() - 7 * 86400;
    $rows = $wpdb->get_results($wpdb->prepare("SELECT COALESCE(rule_key,'manual') rk, status, COUNT(*) n FROM $t WHERE created>=%d GROUP BY rk, status", $since), ARRAY_A);
    $sent = 0; $ok = 0; $bad = 0; $by = array(); $late = 0;
    foreach ($rows as $r) {
        $n = (int) $r['n'];
        if (in_array($r['status'], array('sent', 'delivered', 'read'), true)) { $sent += $n; $by[$r['rk']] = (isset($by[$r['rk']]) ? $by[$r['rk']] : 0) + $n; }
        if (in_array($r['status'], array('delivered', 'read'), true)) { $ok += $n; }
        if ($r['status'] === 'failed') { $bad += $n; }
        if ($r['rk'] === 'teacher_late') { $late += $n; }
    }
    arsort($by);
    $top = array();
    foreach (array_slice($by, 0, 4, true) as $k => $n) { $top[] = '• ' . sgb_rule_label($k) . ': ' . $n; }
    $txt = "📊 ملخص الأسبوع — مساعد سين جيم\n\n• رسائل أُرسلت: $sent\n• وصلت للمستلمين: $ok\n• فشلت: $bad\n• تنبيهات تأخير التصوير: $late\n"
        . ($top ? "\nأكثر الرسائل:\n" . implode("\n", $top) . "\n" : '') . "\nيوم موفّق 💜";
    return sgb_enqueue('staff', $d['phone'], $txt, array('rule' => 'manager_digest', 'priority' => 1, 'dedupe' => 'digest:' . sgb_cairo('o-W'), 'dedupe_hours' => $force ? 1 : 150));
}
add_action('sgb_cron', function () {
    if ((int) sgb_cairo('w') === 5 && (int) sgb_cairo('G') >= 10) { sgb_send_digest(false); }
}, 30);

/* ───────── تقرير تأخير المدرسين (الشهر الحالي) ───────── */
add_filter('sgb_report', function ($r) {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    $month = (new DateTime('first day of this month 00:00:00', sgb_tz()))->getTimestamp();
    $rows = $wpdb->get_results($wpdb->prepare("SELECT to_phone, COUNT(*) n FROM $t WHERE rule_key='teacher_late' AND created>=%d AND status<>'failed' GROUP BY to_phone ORDER BY n DESC LIMIT 10", $month), ARRAY_A);
    $names = get_transient('sgb_names');
    if ($names === false) {
        $names = array();
        $st = function_exists('sgb_import_fetch_state') ? sgb_import_fetch_state() : null;
        if (is_array($st) && !empty($st['contacts'])) {
            foreach ($st['contacts'] as $c) {
                $nm = '';
                foreach (array('name', 'display_name', 'full_name') as $f) { if (!empty($c[$f])) { $nm = (string) $c[$f]; break; } }
                if (!empty($c['phone'])) { $names[sgb_phone($c['phone'])] = $nm; }
            }
        }
        set_transient('sgb_names', $names, 600);
    }
    $late = array();
    foreach ($rows as $x) { $late[] = array('name' => isset($names[$x['to_phone']]) ? $names[$x['to_phone']] : '', 'phone' => sgb_mask($x['to_phone']), 'n' => (int) $x['n']); }
    $r['late'] = $late;
    $r['digest'] = array_replace(array('enabled' => 0, 'phone' => ''), (array) get_option('sgb_digest', array()));
    if ($r['digest']['phone']) { $r['digest']['phone'] = sgb_mask($r['digest']['phone']); }
    $r['warmup'] = (int) get_option('sgb_warmup', 1);
    $r['last_backup'] = (int) get_option('sgb_last_backup', 0);
    return $r;
});

/* ───────── نسخة احتياطية يومية ───────── */
function sgb_backup() {
    global $wpdb;
    $u = wp_upload_dir();
    $dir = $u['basedir'] . '/sgb-backup';
    wp_mkdir_p($dir);
    @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    @file_put_contents($dir . '/index.php', "<?php\n// silence\n");
    $s = sgb_settings();
    unset($s['api_key'], $s['app_secret'], $s['verify_token']);
    foreach ($s['channels'] as $k => $c) { $s['channels'][$k]['token'] = $c['token'] ? '[محفوظ في الموقع]' : ''; }
    $t = $wpdb->prefix . 'sgb_outbox';
    $data = array(
        'time' => time(), 'version' => SGB_VER, 'settings' => $s,
        'import' => get_option('sgb_import', array()), 'optout' => get_option('sgb_optout', array()), 'digest' => get_option('sgb_digest', array()),
        'outbox_30d' => $wpdb->get_results($wpdb->prepare("SELECT id,channel,to_phone,rule_key,status,error,created,sent_at,body FROM $t WHERE created>=%d ORDER BY id DESC LIMIT 20000", time() - 30 * 86400), ARRAY_A),
    );
    $name = $dir . '/backup-' . sgb_cairo('Y-m-d') . '-' . substr(md5(wp_salt() . $dir), 0, 8) . '.json';
    file_put_contents($name, wp_json_encode($data, JSON_UNESCAPED_UNICODE));
    $files = glob($dir . '/backup-*.json');
    sort($files);
    foreach (array_slice($files, 0, max(0, count($files) - 14)) as $old) { @unlink($old); }
    update_option('sgb_last_backup', time(), false);
    return $name;
}
add_action('sgb_cron', function () {
    if ((int) get_option('sgb_last_backup', 0) < time() - 86400) { sgb_backup(); }
}, 40);


/** 2.10.2: حارس التسليم — لو أُرسلت رسائل كثيرة ولم يصل تأكيد استلام لأي منها (والتأكيدات شغالة لهذا الرقم)، نوقف الإرسال لحماية الرقم */
function sgb_delivery_guard($ch) {
    global $wpdb;
    // عاصفة طلبات إعادة فك التشفير: 8+ رسائل وأغلبها (70%+) المستلم طلب إعادة إرسالها = غالبًا «في انتظار هذه الرسالة»
    if (!get_transient('sgb_rg_' . $ch)) {
        set_transient('sgb_rg_' . $ch, 1, 300);
        $rs = sgb_rcpt_stats($ch);
        if ($rs['sent'] >= 8 && $rs['retry'] >= 8 && $rs['retry'] * 100 >= 70 * $rs['sent']) {
            update_option('sgb_pause', array('until' => time() + 3 * 3600, 'channel' => $ch, 'reason' => 'أغلب الرسائل المرسلة (' . $rs['retry'] . ' من ' . $rs['sent'] . ') المستلمون طلبوا إعادة فك تشفيرها — احتمال تظهر لهم «في انتظار هذه الرسالة». توقف 3 ساعات.'), false);
            if (function_exists('sgb_alert')) { sgb_alert('retry:' . $ch, 'تحذير: أغلب رسائل ' . ($ch === 'students' ? 'رقم الطلاب' : 'رقم المدرسين') . ' ما فتحتش عند المستلمين (طلبات إعادة فك تشفير ' . $rs['retry'] . ' من ' . $rs['sent'] . '). الإرسال وقف 3 ساعات.', $ch); }
            return true;
        }
    }
    $on = (array) get_option('sgb_rcpt_on', array());
    if (empty($on[$ch])) { return false; }
    if (get_transient('sgb_dg_' . $ch)) { return false; }
    set_transient('sgb_dg_' . $ch, 1, 300);
    $t = $wpdb->prefix . 'sgb_outbox';
    $from = time() - 4 * 3600; $to = time() - 1800;
    $sent = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE channel=%s AND status IN ('sent','delivered','read') AND sent_at>=%d AND sent_at<=%d", $ch, max($from, (int) $on[$ch] - 0), $to));
    if ($sent < 8) { return false; }
    $ok = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE channel=%s AND status IN ('delivered','read') AND sent_at>=%d", $ch, $from));
    if ($ok > 0) { return false; }
    update_option('sgb_pause', array('until' => time() + 3 * 3600, 'channel' => $ch, 'reason' => 'أُرسلت ' . $sent . ' رسائل ولم يصل تأكيد استلام لأي منها — توقف 3 ساعات لحماية الرقم. افحص الرقم وابعت رسالة تجربة.'), false);
    if (function_exists('sgb_alert')) { sgb_alert('nodeliv:' . $ch, 'أُرسلت ' . $sent . ' رسائل من ' . ($ch === 'students' ? 'رقم الطلاب' : 'رقم المدرسين') . ' ولم يتأكد استلام أي منها. الإرسال وقف 3 ساعات لحماية الرقم.', $ch); }
    return true;
}


/** 2.10.5: إحصاءات التسليم للمراقبة: مُرسَل / وصل تأكيد استلام / طلبات إعادة فك التشفير في فترة */
function sgb_rcpt_stats($ch, $secs = 7200) {
    global $wpdb;
    $t = $wpdb->prefix . 'sgb_outbox';
    $from = time() - $secs;
    $sent = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE channel=%s AND status IN ('sent','delivered','read') AND sent_at>=%d AND sent_at<=%d", $ch, $from, time() - 120));
    $dlv = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE channel=%s AND status IN ('delivered','read') AND sent_at>=%d", $ch, $from));
    $log = (array) get_option('sgb_retry_log', array());
    $ids = array();
    foreach (isset($log[$ch]) ? (array) $log[$ch] : array() as $e) { if ((int) $e[0] >= $from) { $ids[(int) $e[1]] = 1; } }
    return array('sent' => $sent, 'delivered' => $dlv, 'retry' => count($ids));
}
