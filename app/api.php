<?php
/* বাসুদেব যোগাশ্রম হিসাব অ্যাপ: JSON API
   Data: <ashram-data>/hisab/*.json  (outside public_html, safe from Git deploys)
   Auth: bearer token (hashed on server). Roles: admin (Gurudev) / user. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const MAX_USERS = 10;
const TOKEN_DAYS = 30;
const IDLE_SECONDS = 300; // server-side idle limit; the app itself logs out after 3 minutes
/* the 14 areas of the মাসিক প্রণামী register book, in its খাতা order */
const AREAS_DEFAULT = ['রাউজান-১', 'রাংগুনিয়া-১', 'রাংগুনিয়া-২', 'চৌধুরীহাট-১', 'হাটহাজারী-১',
    'শহর-১', 'শহর-২', 'শহর-৩', 'শহর-৪', 'রাউজান-২', 'ফটিকছড়ি-১',
    'পটিয়া-১', 'নন্দীরহাট/নেহালপুর-১', 'চৌধুরীহাট-২', 'শহর-৫'];
/* "১নং রাংগুনিয়া এলাকা" (register style) → "রাংগুনিয়া-১" */
function short_area(string $a): string {
    return preg_match('/^(\S+)নং\s+(.+?)\s+এলাকা$/u', trim($a), $m) ? $m[2] . '-' . $m[1] : $a;
}
const CATS_DEFAULT = [
    'income' => ['এককালীন অনুদান', 'মাসিক প্রণামী', 'আজীবন সদস্য ফি', 'প্রণামী / দানবাক্স', 'পূজা-যজ্ঞ-উৎসব অনুদান', 'প্রসাদ সেবা', 'অনাথ আশ্রম অনুদান', 'বিদ্যালয় অনুদান', 'নির্মাণ অনুদান', 'অন্যান্য আয়'],
    'daily' => ['বাজার ও খাদ্য সামগ্রী', 'চাল-ডাল (মজুদ)', 'পূজা ও ভোগ সামগ্রী', 'বিদ্যুৎ বিল', 'গ্যাস / জ্বালানি', 'কর্মচারী বেতন', 'শিক্ষক বেতন', 'চিকিৎসা', 'শিক্ষা উপকরণ', 'যাতায়াত', 'মেরামত ও রক্ষণাবেক্ষণ', 'অন্যান্য খরচ'],
    'construction' => ['রড', 'সিমেন্ট', 'ইট', 'বালু / পাথর', 'শ্রমিক মজুরি', 'ঠিকাদার বিল', 'কাঠ / দরজা-জানালা', 'বিদ্যুৎ ও স্যানিটারি', 'রং', 'পরিবহন', 'অন্যান্য নির্মাণ'],
];
const CAT_FIXED = 'মাসিক প্রণামী'; // used by the 12-month grid, cannot be removed
const LISTS = ['monthly' => 'মাসিক প্রণামী', 'land' => 'ভূমিদাতা', 'life' => 'আজীবন সদস্য'];
const KINDS = ['income' => 'অনুদান/আয়', 'daily' => 'দৈনিক খরচ', 'construction' => 'নির্মাণ খরচ'];

/* ---------- storage with locking ---------- */
function hdir(): string {
    $d = data_dir() . '/hisab';
    if (!is_dir($d)) { @mkdir($d, 0750, true); @file_put_contents("$d/.htaccess", "Require all denied\n"); }
    return $d;
}
function hread(string $name, $default = []) {
    $f = hdir() . "/$name.json";
    if (!file_exists($f)) return $default;
    $d = json_decode((string)file_get_contents($f), true);
    return is_array($d) ? $d : $default;
}
function hwrite(string $name, $data): void {
    $f = hdir() . "/$name.json";
    $tmp = $f . '.tmp' . bin2hex(random_bytes(4));
    file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
    rename($tmp, $f);
}
/* read-modify-write under one exclusive lock so two phones never overwrite each other */
function hmutate(string $name, callable $fn, $default = []) {
    $lock = fopen(hdir() . "/$name.lock", 'c');
    flock($lock, LOCK_EX);
    try {
        $data = hread($name, $default);
        $result = $fn($data);
        hwrite($name, $data);
        daily_backup($name);
        return $result;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}
function daily_backup(string $name): void {
    $dir = hdir() . '/backups';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $b = "$dir/$name-" . date('Ymd') . '.json';
    if (!file_exists($b)) {
        @copy(hdir() . "/$name.json", $b);
        $olds = glob("$dir/$name-*.json") ?: []; sort($olds);
        while (count($olds) > 90) @unlink(array_shift($olds));
    }
}
function audit(array $u, string $what, array $extra = []): void {
    $line = json_encode(['t' => date('Y-m-d H:i:s'), 'uid' => $u['id'] ?? '', 'who' => $u['name'] ?? '', 'what' => $what] + $extra, JSON_UNESCAPED_UNICODE);
    file_put_contents(hdir() . '/audit.log', $line . "\n", FILE_APPEND | LOCK_EX);
}

/* ---------- helpers ---------- */
function out($data, int $code = 200): never {
    http_response_code($code);
    $body = json_encode($data, JSON_UNESCAPED_UNICODE);
    /* lists are large and compress about ten times; small answers go as they are */
    if (strlen($body) > 2048 && function_exists('gzencode') && !headers_sent() && !ini_get('zlib.output_compression')
        && str_contains((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')) {
        $body = gzencode($body, 5);
        header('Content-Encoding: gzip'); header('Vary: Accept-Encoding');
    }
    header('Content-Length: ' . strlen($body));
    echo $body; exit;
}
function fail(string $msg, int $code = 400): never { out(['ok' => false, 'error' => $msg], $code); }
function str_in(array $in, string $k, int $max = 200): string { return mb_substr(trim((string)($in[$k] ?? '')), 0, $max); }
function norm_mobile(string $v): string {
    $d = preg_replace('/\D/', '', strtr($v, ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9']));
    if (str_starts_with($d, '880')) $d = substr($d, 2); elseif (str_starts_with($d, '88')) $d = substr($d, 2);
    return preg_match('/^01[3-9]\d{8}$/', $d) ? $d : '';
}
function amount_in(array $in, string $k = 'amount', bool $required = true): float {
    $raw = strtr((string)($in[$k] ?? ''), ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9', ','=>'']);
    $a = is_numeric($raw) ? round((float)$raw, 2) : 0.0;
    if ($required && $a <= 0) fail('টাকার পরিমাণ শূন্যের বেশি হতে হবে।');
    if ($a > 100000000) fail('টাকার পরিমাণ ঠিক নেই।');
    return max(0.0, $a);
}
/* area list for মাসিক প্রণামী; "অন্যান্য" is always there and always last */
function cats_list(): array {
    cats_migrate();
    $c = hread('categories', CATS_DEFAULT) + CATS_DEFAULT;
    if (!in_array(CAT_FIXED, $c['income'], true)) array_splice($c['income'], 1, 0, [CAT_FIXED]);
    return $c;
}
/* one-time category changes for lists already saved on the server (runs once, so the admin can still remove them later) */
function cats_migrate(): void {
    if (hread('migrations', [])['cats_2026_11_puja'] ?? false) return;
    $lock = fopen(hdir() . '/migrations.lock', 'c'); flock($lock, LOCK_EX);
    if (!(hread('migrations', [])['cats_2026_11_puja'] ?? false)) {
        $old = 'পূজা-উৎসব অনুদান'; $new = 'পূজা-যজ্ঞ-উৎসব অনুদান';
        $c = hread('categories', null);
        if (is_array($c) && isset($c['income'])) {
            foreach ($c['income'] as &$x) if ($x === $old) $x = $new;
            unset($x);
            if (!in_array('প্রসাদ সেবা', $c['income'], true)) {
                $i = array_search($new, $c['income'], true);
                array_splice($c['income'], $i === false ? count($c['income']) : $i + 1, 0, ['প্রসাদ সেবা']);
            }
            hwrite('categories', $c);
        }
        /* earlier entries move to the new name so reports show one line */
        foreach (glob(hdir() . '/ledger-*.json') ?: [] as $f)
            hmutate(basename($f, '.json'), function (&$l) use ($old, $new) { foreach ($l as &$r) if (($r['category'] ?? '') === $old) $r['category'] = $new; });
        hwrite('migrations', hread('migrations', []) + ['cats_2026_11_puja' => date('Y-m-d H:i:s')]);
    }
    flock($lock, LOCK_UN); fclose($lock);
}
/* one-time switch from the first 5 areas to the register's 14; people move to the matching ১নং area */
function areas_migrate(): void {
    $mg = hread('migrations', []);
    if (($mg['areas_2026_11_register'] ?? false) && ($mg['areas_2026_11_short'] ?? false) && ($mg['areas_2026_11_shohor5'] ?? false)) return;
    $lock = fopen(hdir() . '/migrations.lock', 'c'); flock($lock, LOCK_EX);
    if (!(hread('migrations', [])['areas_2026_11_register'] ?? false)) {
        $map = ['রাউজান' => '১নং রাউজান এলাকা', 'রাঙ্গুনিয়া' => '১নং রাংগুনিয়া এলাকা', 'হাটহাজারী' => '১নং হাটহাজারী এলাকা',
                'চট্টগ্রাম শহর' => '১নং শহর এলাকা', 'ফটিকছড়ি' => '১নং ফটিকছড়ি এলাকা'];
        $old = hread('areas', null);
        $extra = is_array($old) ? array_values(array_filter($old, fn($a) => !isset($map[$a]) && !in_array($a, AREAS_DEFAULT, true) && $a !== 'অন্যান্য')) : [];
        hwrite('areas', array_merge(AREAS_DEFAULT, $extra)); // areas the admin added stay, after the 14
        hmutate('people', function (&$p) use ($map) { foreach ($p as &$x) if (isset($map[$x['area'] ?? ''])) $x['area'] = $map[$x['area']]; });
        hwrite('migrations', hread('migrations', []) + ['areas_2026_11_register' => date('Y-m-d H:i:s')]);
    }
    if (!(hread('migrations', [])['areas_2026_11_short'] ?? false)) {
        /* register names shortened: ১নং রাংগুনিয়া এলাকা → রাংগুনিয়া-১, order and admin-added areas kept */
        hwrite('areas', array_values(array_unique(array_map('short_area', hread('areas', AREAS_DEFAULT)))));
        hmutate('people', function (&$p) { foreach ($p as &$x) if (isset($x['area'])) $x['area'] = short_area((string)$x['area']); });
        hwrite('migrations', hread('migrations', []) + ['areas_2026_11_short' => date('Y-m-d H:i:s')]);
    }
    if (!(hread('migrations', [])['areas_2026_11_shohor5'] ?? false)) {
        /* register serials above 3000 get their own area শহর-৫; members who were in অন্যান্য move there */
        $a = hread('areas', AREAS_DEFAULT);
        if (!in_array('শহর-৫', $a, true)) {
            $i = array_search('চৌধুরীহাট-২', $a, true);
            array_splice($a, $i === false ? count($a) : $i + 1, 0, ['শহর-৫']);
            hwrite('areas', array_values($a));
        }
        hmutate('people', function (&$p) { foreach ($p as &$x) if ($x['list'] === 'monthly' && ($x['area'] ?? '') === 'অন্যান্য') $x['area'] = 'শহর-৫'; });
        hwrite('migrations', hread('migrations', []) + ['areas_2026_11_shohor5' => date('Y-m-d H:i:s')]);
    }
    flock($lock, LOCK_UN); fclose($lock);
}
function areas_list(): array {
    areas_migrate();
    $a = array_values(array_filter(hread('areas', AREAS_DEFAULT), fn($x) => $x !== 'অন্যান্য'));
    /* অন্যান্য shows only while someone is in it (e.g. an import row with an unknown area) */
    foreach (hread('people') as $x) if (empty($x['deleted']) && ($x['list'] ?? '') === 'monthly' && ($x['area'] ?? '') === 'অন্যান্য') { $a[] = 'অন্যান্য'; break; }
    return $a;
}
/* Banglish land words and digits to Bangla (same rules as the app) */
function land_bn(string $t): string {
    $rules = [
        '/\b(sho|sha|so|sa)t(o|a)?(k|ng?sho|ngsho|nsho|angsh?o)\b/i' => 'শতক', '/\bdecimals?\b|\bdec\b/i' => 'শতক',
        '/\bk(a|o)a?th?a\b|\bkata\b/i' => 'কাঠা', '/\bbig?h?a\b/i' => 'বিঘা', '/\bka+ni\b/i' => 'কানি', '/\bg(o|a)nd(a|o)\b/i' => 'গণ্ডা',
        '/\bk(o|a)ra\b/i' => 'কড়া', '/\b(acre|akor|ekor|okor)s?\b/i' => 'একর', '/\b(o|a)jut(a|o)ng?sho\b/i' => 'অযুতাংশ',
        '/\bm(o|a)u?u?za\b|\bmouja\b/i' => 'মৌজা', '/\bdag\b/i' => 'দাগ', '/\bkh?(a|o)tt?i?y?an\b/i' => 'খতিয়ান', '/\bjomi\b/i' => 'জমি', '/\bch?(o|a)t(o|a)k\b/i' => 'ছটাক',
        '/\bno\.?(?=\s|$)/i' => 'নং', '/\band\b/i' => 'ও'];
    foreach ($rules as $re => $bn) $t = preg_replace($re, $bn, $t);
    return bn_digits($t);
}
function public_user(array $u): array { return ['id' => $u['id'], 'username' => $u['username'], 'name' => $u['name'], 'role' => $u['role'], 'scope' => $u['role'] === 'admin' ? '' : ($u['scope'] ?? ''), 'active' => $u['active'] ?? true, 'created' => $u['created'] ?? '']; }

/* totals of each year's ledger, kept in a small cache so that the app can load one year at a time
   and still show correct opening balances and project totals */
function year_sums(): array {
    $cache = hread('yearsums', []); $res = []; $dirty = false;
    clearstatcache();
    foreach (glob(hdir() . '/ledger-*.json') ?: [] as $f) {
        if (!preg_match('/ledger-(\d{4})\.json$/', $f, $m)) continue;
        $y = $m[1]; $stamp = filemtime($f) . '-' . filesize($f);
        if (($cache[$y]['stamp'] ?? '') !== $stamp) {
            $t = ['stamp' => $stamp, 'n' => 0, 'income' => 0, 'daily' => 0, 'construction' => 0, 'proj' => []];
            foreach (hread("ledger-$y") as $r) {
                if (!empty($r['deleted']) || !isset($t[$r['kind']])) continue;
                $t['n']++; $t[$r['kind']] += (float)$r['amount'];
                if ($r['kind'] === 'construction') { $k = ($r['project'] ?? '') !== '' ? $r['project'] : '—'; $t['proj'][$k] = ($t['proj'][$k] ?? 0) + (float)$r['amount']; }
            }
            $cache[$y] = $t; $dirty = true;
        }
        $res[$y] = $cache[$y];
    }
    if ($dirty) hwrite('yearsums', $cache);
    ksort($res);
    return $res;
}

/* a user with scope "monthly" collects মাসিক প্রণামী only: sees that list and can do nothing else */
function only_monthly(array $u): bool { return $u['role'] !== 'admin' && ($u['scope'] ?? '') === 'monthly'; }

/* ---------- স্কুল ও কলেজ ----------
   The ashram runs the school, so its costs and salaries are ordinary দৈনিক খরচ entries of the ashram ledger,
   marked with school = cost | salary. Only the staff list (with salaries) is stored separately. */
const SCHOOL_PREFIX = 'স্কুল: ';
const SCHOOL_SALARY_CAT = 'স্কুল: শিক্ষক ও স্টাফের বেতন';
const SCHOOL_CATS = ['শিক্ষা উপকরণ', 'বই, খাতা ও স্টেশনারি', 'বিদ্যুৎ, পানি ও গ্যাস', 'মেরামত ও রক্ষণাবেক্ষণ', 'আসবাবপত্র', 'পরীক্ষা খরচ',
    'অনুষ্ঠান ও খেলাধুলা', 'যাতায়াত', 'আপ্যায়ন', 'অফিস খরচ', 'অন্যান্য'];
const STAFF_TYPES = ['teacher' => 'শিক্ষক', 'staff' => 'স্টাফ'];
function school_guard(array $u): void { if (only_monthly($u)) fail('আপনার অ্যাকাউন্ট থেকে শুধু মাসিক প্রণামীর কাজ করা যায়।', 403); }
/* the staff list with salaries goes to the admin only */
function school_data(array $u): array {
    return ['ok' => true, 'cats' => SCHOOL_CATS, 'prefix' => SCHOOL_PREFIX, 'staff' => $u['role'] === 'admin' ? hread('school-staff') : []];
}
function school_ledger_add(array $rec): array {
    return hmutate('ledger-' . substr($rec['date'], 0, 4), function (&$l) use ($rec) {
        $max = 0;
        foreach ($l as $r) if ($r['date'] === $rec['date'] && $r['kind'] === $rec['kind']) $max = max($max, (int)$r['serial']);
        $rec['serial'] = $max + 1; $l[] = $rec;
        return $rec;
    });
}
/* keep a staff member's বেতন record in step when the admin edits, deletes or restores the ledger entry */
function school_salary_sync(array $done, string $how): void {
    if (($done['school'] ?? '') !== 'salary' || empty($done['staffId']) || empty($done['month'])) return;
    hmutate('school-staff', function (&$st) use ($done, $how) {
        foreach ($st as &$x) if ($x['id'] === $done['staffId']) {
            $mine = ($x['paid'][$done['month']]['entry'] ?? '') === $done['id'];
            if ($how === 'delete') { if ($mine) unset($x['paid'][$done['month']]); }
            elseif ($how === 'update') { if ($mine) $x['paid'][$done['month']] = array_merge($x['paid'][$done['month']], ['amount' => $done['amount'], 'date' => $done['date']]); }
            elseif (empty($x['paid'][$done['month']])) $x['paid'][$done['month']] = ['amount' => $done['amount'], 'date' => $done['date'], 'entry' => $done['id'], 'by' => $done['by']];
        }
    });
}

/* one time: the school's teacher and staff list as given on 14 Nov 2026 (name and post only; salaries are entered by the admin) */
function school_staff_seed(): void {
    if (hread('migrations', [])['school_staff_2026_11'] ?? false) return;
    $lock = fopen(hdir() . '/migrations.lock', 'c'); flock($lock, LOCK_EX);
    if (!(hread('migrations', [])['school_staff_2026_11'] ?? false)) {
        $T = 'সহকারী শিক্ষক';
        $list = [['মি. সুদর্শন চক্রবর্ত্তী', 'ভারপ্রাপ্ত প্রধান শিক্ষক'], ['মি. সৌরভ দে', $T], ['মিসেস. লাবণী দে', $T], ['মিসেস. টিকলি মল্লিক', $T],
            ['মিসেস. কাঞ্চি চৌধুরী', $T], ['মি. কনক বৈষ্ণব', $T], ['মি. সাত্বিক দাশ', $T], ['মি. জয়দেব দত্ত', $T], ['মি. অমিতাভ ঘোষ', $T],
            ['মি. মলয় কৃষ্ণ রায়', $T], ['মি. রনি চৌধুরী', $T], ['মি. সজীব পাল', $T], ['মি. সৈকত বৈদ্য', 'সহকারী প্রধান শিক্ষক'],
            ['মি. বিশ্বপতি ত্রিপুরা', $T], ['মি. জুয়েল মজুমদার', $T], ['মি. অন্তর দাশ', '', 'staff']];
        hmutate('school-staff', function (&$st) use ($list) {
            $have = []; foreach ($st as $x) if (empty($x['deleted'])) $have[$x['name']] = 1;
            foreach ($list as $r) {
                if (isset($have[$r[0]])) continue;
                $st[] = ['id' => new_id(), 'name' => $r[0], 'post' => $r[1], 'type' => $r[2] ?? 'teacher', 'subject' => '', 'mobile' => '', 'address' => '',
                    'joinDate' => '', 'salary' => 0, 'note' => '', 'active' => true, 'paid' => [], 'by' => '', 'createdAt' => date('Y-m-d H:i:s')];
            }
        });
        hwrite('migrations', hread('migrations', []) + ['school_staff_2026_11' => date('Y-m-d H:i:s')]);
    }
    flock($lock, LOCK_UN); fclose($lock);
}

/* one time: addresses of land donors as printed on the ashram's donor boards (photos of 14 Nov 2026).
   Only fills a donor whose address is still empty; nothing already written is changed. */
function land_addr_fill(): void {
    if (hread('migrations', [])['land_addr_2026_11'] ?? false) return;
    $lock = fopen(hdir() . '/migrations.lock', 'c'); flock($lock, LOCK_EX);
    if (!(hread('migrations', [])['land_addr_2026_11'] ?? false)) {
        $addr = [
            'সুভাষ চন্দ্র রায় পার্থ' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'শ্রী সুমন সাহা' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'শ্রী অজিত কুমার সিংহ' => 'চিকদাইর, রাউজান, চট্টগ্রাম',
            'শ্রীমতি লাকী ঘোষ/জীকু ঘোষ' => 'কালুরঘাট, মোহরা, চট্টগ্রাম',
            'শ্রী দিলীপ কুমার ধর' => 'গাছবাড়িয়া, চন্দনাইশ, চট্টগ্রাম',
            'ডা: প্রদীপ কান্তি চৌধুরী' => 'গহিরা, রাউজান, চট্টগ্রাম',
            'শ্রী দোলন কান্তি ধর' => 'রহমতগঞ্জ, চট্টগ্রাম',
            'শ্রীমতি শিল্পী পাল' => 'বিবিরহাট, ফটিকছড়ি, চট্টগ্রাম',
            'শ্রী অশেষ পাল/মৈত্রী নন্দী' => 'সদরঘাট, চট্টগ্রাম',
            'শ্রী অমর কান্তি দাশ' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'বেবী রানী দাশ' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'শ্রী তন্ময় দাশ/শ্রী মতিলাল বিশ্বাস' => 'চক্রশালা, পটিয়া, চট্টগ্রাম',
            'ইঞ্জি: সঞ্জয় কান্তি দে' => 'জামালখান, চট্টগ্রাম',
            'শ্রী মধুসূদন ধর' => 'আমেরিকা প্রবাসী',
            'ডা: শ্রী মুকুল দেবনাথ' => 'শিলক, রাঙ্গুনিয়া, চট্টগ্রাম',
            'শ্রী দীপঙ্কর চৌধুরী/শ্রী শুভঙ্কর চৌধুরী' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'শান্তা চৌধুরী' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'স্বর্গীয় মৃদুল কান্তি চৌধুরী' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'শ্রীমতি ঝুনু চৌধুরী' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'শ্রী গৌরাঙ্গ দাশ' => 'রাঙ্গামাটি পার্বত্য জেলা',
            'শ্রীমৎ স্বামী বাসুদেবানন্দ গিরি মহারাজ (পক্ষে : স্বপন দাশ গুপ্ত)' => 'রাউজান, চট্টগ্রাম',
            'শ্রী হারাধন মহাজন' => 'গহিরা, রাউজান, চট্টগ্রাম',
            'ডা: গৌতম চৌধুরী/শ্রীমতি গোপা চৌধুরী' => 'জামালখান, চট্টগ্রাম',
            'শ্রী প্রিয়তোষ সরকার' => 'বীনাজুরী, রাউজান, চট্টগ্রাম',
            'শ্রী নব কুমার বিশ্বাস' => 'মেহেদীবাগ, চট্টগ্রাম',
            'শ্রী সনজীব কুমার নাথ/ শ্রীমতি কণিকা নাথ' => 'মিরেশ্বরাই, চট্টগ্রাম',
            'শ্রী স্বপন দাশ গুপ্ত' => 'রাউজান, চট্টগ্রাম',
            'টুটন সাহা' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'সুভাষ চন্দ্র রায় (পার্থ)' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'সনজীব কুমার নাথ/শ্রীমতি কণিকা নাথ/প্রমিলা নাথ(মা)' => 'মিরেশ্বরাই, চট্টগ্রাম',
            'ডা: শ্রী বিশ্বনাথ শর্ম্মা' => 'হাটহাজারী, চট্টগ্রাম',
            'সঞ্জয় কান্তি দে' => 'জামালখান, চট্টগ্রাম',
            'শ্রী সুমন ধর' => 'চিকদাইর, রাউজান, চট্টগ্রাম',
            'শ্রী সুভাষ ভট্টাচার্য্য' => 'মুন্সিরঘাটা, রাউজান, চট্টগ্রাম',
            'শ্রী সুধীর কুমার দে' => 'রাঙ্গামাটি পার্বত্য জেলা',
            'ডা: শ্রী প্রদীপ কান্তি চৌধুরী' => 'গহিরা, রাউজান, চট্টগ্রাম',
            'শ্রী প্রসূন কান্তি দাশ' => 'মুন্সিরঘাটা, রাউজান, চট্টগ্রাম',
            'শ্রী তাপস দাশ গুপ্ত' => 'সুলতানপুর, রাউজান, চট্টগ্রাম',
            'ডা: শ্রী মৃদুল কান্তি দে' => 'লালখান বাজার, চট্টগ্রাম',
            'উষা রানী দাশ' => 'হাজারী লেইন, চট্টগ্রাম',
            'সঞ্জন নন্দী' => 'বেতাগী, রাঙ্গুনিয়া, চট্টগ্রাম',
            'ডা: মুকুল দেব নাথ' => 'শিলক, রাঙ্গুনিয়া, চট্টগ্রাম',
            'সুমন ধর' => 'চিকদাইর, রাউজান, চট্টগ্রাম',
            'পাপড়ি শীল' => 'সদরঘাট, চট্টগ্রাম',
            'ডা: কৃষ্ণা দত্ত' => 'আসকারদিঘী পাড়, চট্টগ্রাম',
            'শুভংকর চৌধুরী' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'শ্রীমতি রীনা মজুমদার' => 'গঙ্গাবাড়ী, কোতোয়ালী, চট্টগ্রাম',
            'শ্রী প্রশান্ত দাশ' => 'চট্টগ্রাম',
            'শ্রী উজ্জ্বল কুমার দে' => 'ডাবুয়া, রাউজান, চট্টগ্রাম',
            'অধ্যাপক সম্ভুনাথ দাশ' => 'নন্দনকানন, চট্টগ্রাম',
            'শ্রী তপন গুপ্ত' => 'নন্দীরহাট, হাটহাজারী, চট্টগ্রাম',
            'শ্রী হরিপদ দে' => 'চট্টগ্রাম',
            'শ্রী অসীম সাহা' => 'নন্দীরহাট, হাটহাজারী, চট্টগ্রাম',
            'শ্রী সুমন চন্দ্র সোম' => 'নন্দীরহাট, হাটহাজারী, চট্টগ্রাম',
            'শ্রী সুভাষ চন্দ্র সাহা' => 'নন্দীরহাট, হাটহাজারী, চট্টগ্রাম',
            'শ্রী পরিমল সিকদার' => 'গোসাইলডাঙ্গা, চট্টগ্রাম',
            'শিল্পী পাল' => 'বিবিরহাট, ফটিকছড়ি, চট্টগ্রাম',
            'নিবেদিতা ভট্টাচার্য্য/প্রশান্ত ভট্টাচার্য্য' => 'দেওয়ানজী পুকুর পাড়, চট্টগ্রাম',
            'শ্রী অশেষ পাল' => 'সদরঘাট, চট্টগ্রাম',
            'শ্রী পুলিন কুমার বিশ্বাস' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'উজ্জল শীল' => 'মুন্সিরঘাটা, রাউজান, চট্টগ্রাম',
            'ডা: পারিজাত বিশ্বাস/ডা: রাজদ্বীপ বিশ্বাস' => 'চট্টগ্রাম',
            'ছায়া সংগঠন' => 'চট্টগ্রাম',
            'শ্রী মনিলাল দাশ' => 'নন্দনকানন, চট্টগ্রাম',
            'শ্রী দৌদুল দত্ত' => 'চট্টগ্রাম',
            'শ্রী সন্তোষ নন্দী' => 'হাটহাজারী, চট্টগ্রাম',
            'পুলক দেব' => 'কাজিরহাট, ভূজপুর, চট্টগ্রাম',
            'শ্রী বাসুদেব দে' => 'রাঙ্গুনিয়া, চট্টগ্রাম',
            'শুভজিৎ বিশ্বাস অভি' => 'চক্রশালা, পটিয়া, চট্টগ্রাম',
            'স্বর্গীয় মিঠুন সিকদার' => 'গোসাইলডাঙ্গা, চট্টগ্রাম',
            'শ্রী নবকুমার বিশ্বাস' => 'মেহেদীবাগ, চট্টগ্রাম',
            'শ্রী পলাশ চন্দ্র দাস' => 'নোয়াখালী',
            'শ্রী সুলাল কান্তি সূত্রধর/বিউটি রানী সূত্রধর' => 'কাঞ্চনপুর, ফটিকছড়ি, চট্টগ্রাম',
            'সিং মং থোয়াইন' => 'বান্দরবান পার্বত্য জেলা',
            'শ্রী রতি রঞ্জন দাশ' => 'মিরেশ্বরাই, চট্টগ্রাম',
            'শ্রী শ্যামল কান্তি বণিক' => 'হাটহাজারী, চট্টগ্রাম',
            'শ্রী প্রদীপ বিশ্বাস/শ্রীমতি সুনন্দা বিশ্বাস' => 'চট্টগ্রাম',
            'শ্রী বাসুদেব সিংহ' => 'কুণ্ডেশ্বরী, রাউজান, চট্টগ্রাম',
            'শ্রীমতি বেবী রানী দাশ' => 'খাতুনগঞ্জ, চট্টগ্রাম',
            'শ্রী প্রশান্ত ভট্টাচার্য্য' => 'দেওয়ানজী পুকুর পাড়, চট্টগ্রাম',
            'শ্রী অনিল কান্তি চৌধুরী' => 'গোসাইলডাঙ্গা, চট্টগ্রাম',
            'শ্রী নীরোদ বরণ শীল' => 'নিশ্চিন্তাপুর, রাঙ্গুনিয়া, চট্টগ্রাম',
            'শ্রী সমরজিৎ দেবনাথ' => 'সীতাকুণ্ড, চট্টগ্রাম',
            'শ্রী শংকর দাশ' => 'নন্দীরহাট, হাটহাজারী, চট্টগ্রাম',
            'ডা: মৃদুল কান্তি দে' => 'লালখান বাজার, চট্টগ্রাম',
            'শ্রী রনজিত কুমার দে' => 'চিকদাইর, রাউজান, চট্টগ্রাম',
            'শ্রী রুবেল দাশ' => 'বোয়ালখালী, চট্টগ্রাম',
            'শ্রীমতি ঝর্না নন্দী' => 'হাজারী লেইন, চট্টগ্রাম',
        ];
        $norm = fn(string $n) => preg_replace('/\s+/u', ' ', trim($n));
        $n = hmutate('people', function (&$p) use ($addr, $norm) {
            $n = 0;
            foreach ($p as &$x) if ($x['list'] === 'land' && empty($x['deleted']) && trim((string)($x['address'] ?? '')) === '' && isset($addr[$norm($x['name'])])) { $x['address'] = $addr[$norm($x['name'])]; $n++; }
            return $n;
        });
        hwrite('migrations', hread('migrations', []) + ['land_addr_2026_11' => date('Y-m-d H:i:s') . " ($n)"]);
    }
    flock($lock, LOCK_UN); fclose($lock);
}

/* one time: the old life-member list (LM-00001 …) was first given with 20,000, then 10,000 each; the right amount is 10,001.
   Only touches imported old members that still show exactly one of those two amounts. */
function life_fee_fix(): void {
    if (hread('migrations', [])['life_fee_2026_11b'] ?? false) return;
    $lock = fopen(hdir() . '/migrations.lock', 'c'); flock($lock, LOCK_EX);
    if (!(hread('migrations', [])['life_fee_2026_11b'] ?? false)) {
        $n = hmutate('people', function (&$p) {
            $n = 0;
            foreach ($p as &$x) if ($x['list'] === 'life' && !empty($x['imported']) && empty($x['feePaid']) && in_array((float)($x['amount'] ?? 0), [20000.0, 10000.0], true)
                && str_contains((string)($x['note'] ?? ''), 'LM-')) { $x['amount'] = 10001; $n++; }
            return $n;
        });
        hwrite('migrations', hread('migrations', []) + ['life_fee_2026_11b' => date('Y-m-d H:i:s') . " ($n)"]);
    }
    flock($lock, LOCK_UN); fclose($lock);
}

/* ---------- অনুষ্ঠান বহি: payments ----------
   A booking has the agreed প্রণামী (amount) and the payments made so far (advance, later instalments).
   Every payment is also an income entry of the ashram ledger (খাত: পূজা-যজ্ঞ-উৎসব অনুদান), so it is in the day's
   accounts and gets the SMS receipt; the entry and the payment stay in step when the admin edits or deletes it.
   'settled' marks a booking as fully paid even if less than the agreed amount came in. */
function booking_cat(): string {
    $c = cats_list()['income'];
    foreach (['পূজা-যজ্ঞ-উৎসব অনুদান', 'এককালীন অনুদান'] as $x) if (in_array($x, $c, true)) return $x;
    return $c[0];
}
function booking_payment(array &$b, float $amount, string $date, string $mode, array $u): array {
    $rec = school_ledger_add(['id' => new_id(), 'date' => $date, 'kind' => 'income', 'category' => booking_cat(), 'amount' => $amount,
        'name' => $b['name'], 'mobile' => $b['mobile'], 'address' => $b['address'], 'project' => '', 'ref' => '', 'mode' => $mode,
        'note' => 'অনুষ্ঠান বুকিং: ' . ($b['occasion'] ?: 'অনুষ্ঠান') . ', অনুষ্ঠানের তারিখ ' . bn_date($b['eventDate']),
        'personId' => '', 'month' => '', 'booking' => $b['id'], 'by' => $u['id'], 'createdAt' => date('Y-m-d H:i:s'), 'sms' => ['status' => 'pending']]);
    $b['payments'][] = ['entry' => $rec['id'], 'amount' => $rec['amount'], 'date' => $date, 'mode' => $mode, 'by' => $u['id'], 'at' => date('Y-m-d H:i:s')];
    return $rec;
}
function booking_pay_input(array $IN, array $u): array {
    $amt = amount_in($IN, 'pay', false);
    $date = str_in($IN, 'payDate', 10); if ($date === '') $date = date('Y-m-d');
    if ($amt > 0) {
        if (!valid_date($date)) fail('জমার তারিখ ঠিক নেই।');
        if ($u['role'] !== 'admin' && ($date > date('Y-m-d') || $date < date('Y-m-d', strtotime('-7 days')))) fail('আজ থেকে ৭ দিনের পুরনো বা ভবিষ্যতের তারিখে জমা লিখতে অ্যাডমিন লাগবে।');
    }
    return [$amt, $date, str_in($IN, 'mode', 30) ?: 'নগদ'];
}
function booking_after_pay(array $u, ?array $rec): void {
    if ($rec && $rec['mobile'] && sms_cfg()['auto'] && sms_cfg()['enabled']) sms_flush($u, $rec['date'], $rec['id']);
}
function booking_pay_sync(array $done, string $how): void {
    if (empty($done['booking'])) return;
    hmutate('bookings', function (&$all) use ($done, $how) {
        foreach ($all as &$b) if ($b['id'] === $done['booking']) {
            $p = array_values(array_filter($b['payments'] ?? [], fn($x) => $x['entry'] !== $done['id']));
            if ($how === 'update' || $how === 'restore') $p[] = ['entry' => $done['id'], 'amount' => $done['amount'], 'date' => $done['date'], 'mode' => $done['mode'] ?? '', 'by' => $done['by'], 'at' => date('Y-m-d H:i:s')];
            usort($p, fn($a, $c) => strcmp($a['date'], $c['date']));
            $b['payments'] = $p;
        }
    });
}
function bookings_live(): array { return array_values(array_filter(hread('bookings'), fn($b) => empty($b['deleted']))); }

/* ---------- auth ---------- */
function auth(bool $adminOnly = false): array {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $tok = str_starts_with($h, 'Bearer ') ? substr($h, 7) : (string)($_POST['token'] ?? $GLOBALS['IN']['token'] ?? '');
    if ($tok === '') fail('লগইন করুন।', 401);
    $tokens = hread('tokens');
    $t = $tokens[hash('sha256', $tok)] ?? null;
    if (!$t || $t['exp'] < time()) fail('লগইনের মেয়াদ শেষ। আবার লগইন করুন।', 401);
    $key = hash('sha256', $tok);
    if (($t['seen'] ?? 0) < time() - IDLE_SECONDS) {
        hmutate('tokens', function (&$all) use ($key) { unset($all[$key]); });
        fail('কিছুক্ষণ কোনো কাজ না হওয়ায় নিরাপত্তার জন্য লগআউট হয়েছে। আবার লগইন করুন।', 401);
    }
    if ($t['seen'] < time() - 20) hmutate('tokens', function (&$all) use ($key) { if (isset($all[$key])) $all[$key]['seen'] = time(); });
    foreach (hread('users') as $u) {
        if ($u['id'] === $t['uid'] && ($u['active'] ?? true)) {
            if ($adminOnly && $u['role'] !== 'admin') fail('এই কাজটি শুধু অ্যাডমিন (গুরুদেব) করতে পারবেন।', 403);
            return $u;
        }
    }
    fail('এই অ্যাকাউন্ট বন্ধ আছে।', 401);
}
function issue_token(array $u): string {
    $tok = bin2hex(random_bytes(24));
    hmutate('tokens', function (&$t) use ($tok, $u) {
        foreach ($t as $k => $v) if ($v['exp'] < time() || ($v['seen'] ?? 0) < time() - IDLE_SECONDS) unset($t[$k]);
        $t[hash('sha256', $tok)] = ['uid' => $u['id'], 'exp' => time() + TOKEN_DAYS * 86400, 'seen' => time()];
    });
    return $tok;
}
function drop_tokens_of(string $uid): void {
    hmutate('tokens', function (&$t) use ($uid) { foreach ($t as $k => $v) if ($v['uid'] === $uid) unset($t[$k]); });
}
/* "login with fingerprint" in the Android app: the phone keeps a long random device key, locked by the phone's
   fingerprint, and trades it here for a normal session. The password itself is never stored on the phone.
   A key dies after 180 days unused, and with any password change, reset or deactivation of the account. */
const DEVICE_DAYS = 180;
function drop_devices_of(string $uid): void {
    hmutate('devices', function (&$d) use ($uid) { foreach ($d as $k => $v) if ($v['uid'] === $uid) unset($d[$k]); });
}

/* ---------- SMS (Robi A2P or any HTTP gateway, configured by admin) ---------- */
function sms_cfg(): array {
    return hread('sms', []) + [
        'enabled' => false, 'method' => 'GET', 'url' => '', 'params' => '', 'success' => '',
        'number_format' => '880', 'auto' => false,
        'template' => 'জয় গুরু। {নাম}, আপনার প্রদত্ত {টাকা} টাকা বাসুদেব যোগাশ্রমে জমা হয়েছে। ক্রমিক {ক্রমিক}, {তারিখ}। ধন্যবাদ।',
    ];
}
function bn_num($n): string { $s = number_format((float)$n, (floor((float)$n) == (float)$n) ? 0 : 2); return bn_digits($s); }
function sms_text(array $r, array $c): string {
    return strtr($c['template'], ['{নাম}' => $r['name'] ?: 'ভক্ত', '{টাকা}' => bn_num($r['amount']), '{তারিখ}' => bn_date($r['date']),
        '{রসিদ}' => $r['ref'] ?: bn_digits((string)$r['serial']), '{ক্রমিক}' => bn_digits((string)$r['serial']),
        '{মাস}' => !empty($r['month']) ? (['জানুয়ারি','ফেব্রুয়ারি','মার্চ','এপ্রিল','মে','জুন','জুলাই','আগস্ট','সেপ্টেম্বর','অক্টোবর','নভেম্বর','ডিসেম্বর'][(int)substr($r['month'], 5, 2) - 1] . ' ' . bn_digits(substr($r['month'], 0, 4))) : bn_date($r['date'])]);
}
function sms_handle(string $mobile, string $text, array $c) {
    $to = $c['number_format'] === '880' ? '88' . $mobile : $mobile;
    $fill = fn(string $s, bool $enc) => strtr($s, ['{to}' => $enc ? rawurlencode($to) : $to, '{msg}' => $enc ? rawurlencode($text) : $text]);
    $ch = curl_init();
    $url = $c['url'];
    if (strtoupper($c['method']) === 'GET') {
        $q = $fill($c['params'], true);
        $url .= $q === '' ? '' : ((str_contains($url, '?') ? '&' : '?') . $q);
        $url = $fill($url, true);
    } else {
        $body = trim($c['params']);
        $isJson = str_starts_with($body, '{');
        $body = $isJson ? strtr($body, ['{to}' => $to, '{msg}' => trim(json_encode($text, JSON_UNESCAPED_UNICODE), '"')]) : $fill($body, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [$isJson ? 'Content-Type: application/json' : 'Content-Type: application/x-www-form-urlencoded']);
    }
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10]);
    return $ch;
}
function sms_result($ch, string $resp, array $c): array {
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    if ($err) return [false, 'সংযোগ ব্যর্থ: ' . $err];
    $ok = $code >= 200 && $code < 300 && ($c['success'] === '' || stripos($resp, $c['success']) !== false);
    return [$ok, mb_substr("HTTP $code: " . trim(strip_tags($resp)), 0, 200)];
}
function sms_send(string $mobile, string $text, array $c): array {
    if (!$c['enabled'] || $c['url'] === '') return [false, 'SMS সেটিংস চালু করা হয়নি'];
    if (!function_exists('curl_init')) return [false, 'সার্ভারে curl নেই'];
    $ch = sms_handle($mobile, $text, $c);
    $resp = (string)curl_exec($ch);
    $r = sms_result($ch, $resp, $c);
    curl_close($ch);
    return $r;
}
/* many messages at once: [[mobile, text], ...] -> [[ok, info], ...] in the same order */
function sms_send_many(array $jobs, array $c): array {
    if (!$c['enabled'] || $c['url'] === '') return array_fill(0, count($jobs), [false, 'SMS সেটিংস চালু করা হয়নি']);
    $mh = curl_multi_init(); $hs = [];
    foreach ($jobs as $k => [$m, $t]) { $hs[$k] = sms_handle($m, $t, $c); curl_multi_add_handle($mh, $hs[$k]); }
    do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $k => $ch) { $out[$k] = sms_result($ch, (string)curl_multi_getcontent($ch), $c); curl_multi_remove_handle($mh, $ch); curl_close($ch); }
    curl_multi_close($mh);
    return $out;
}
/* send all pending receipts for a date; returns [sent, failed] */
function sms_flush(array $u, string $date, ?string $onlyId = null): array {
    $c = sms_cfg();
    if (!$c['enabled']) fail('SMS এখনো চালু হয়নি। অ্যাডমিন সেটিংসে Robi-র তথ্য দিয়ে চালু করুন।');
    $year = substr($date, 0, 4);
    $todo = [];
    foreach (hread("ledger-$year") as $r)
        if ($r['date'] === $date && $r['kind'] === 'income' && $r['mobile'] && empty($r['deleted']) && ($r['sms']['status'] ?? 'pending') !== 'sent' && (!$onlyId || $r['id'] === $onlyId))
            $todo[] = $r;
    $res = [];
    foreach ($todo as $r) { [$ok, $msg] = sms_send($r['mobile'], sms_text($r, $c), $c); $res[$r['id']] = ['status' => $ok ? 'sent' : 'failed', 'at' => date('Y-m-d H:i'), 'info' => $msg]; }
    if ($res) hmutate("ledger-$year", function (&$l) use ($res) { foreach ($l as &$r) if (isset($res[$r['id']])) $r['sms'] = $res[$r['id']]; });
    $sent = count(array_filter($res, fn($x) => $x['status'] === 'sent'));
    audit($u, "SMS পাঠানো $date", ['sent' => $sent, 'failed' => count($res) - $sent]);
    return [$sent, count($res) - $sent];
}

/* land donors carry a running S/N: 001, 002, ... */
function land_next_sn(array $people, string $list = 'land', string $area = ''): string {
    $max = 0;
    foreach ($people as $x) if ($x['list'] === $list && empty($x['deleted']) && ($list !== 'monthly' || ($x['area'] ?? '') === $area) && preg_match('/^\d+$/', (string)($x['memberNo'] ?? ''))) $max = max($max, (int)$x['memberNo']);
    if ($list === 'monthly') return $max ? (string)($max + 1) : '';
    return str_pad((string)($max + 1), 3, '0', STR_PAD_LEFT);
}
function old_ids(array $x): array { preg_match_all('/LD-\d+/', ($x['memberNo'] ?? '') . ' ' . ($x['note'] ?? ''), $m); return $m[0]; }

/* add one ledger entry with the next serial number for its day and type */
function ledger_insert(array $rec): array {
    return hmutate('ledger-' . substr($rec['date'], 0, 4), function (&$l) use ($rec) {
        $max = 0;
        foreach ($l as $r) if ($r['date'] === $rec['date'] && $r['kind'] === $rec['kind']) $max = max($max, (int)$r['serial']);
        $rec['serial'] = $max + 1;
        $l[] = $rec;
        return $rec;
    });
}

/* ---------- request ---------- */
$IN = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
$act = (string)($_GET['a'] ?? $IN['a'] ?? '');
/* After a successful login the page posts the login form here once and is sent straight back. iPhone Safari only offers
   "Save Password" (and later fills it with Face ID) when a form really leaves the page; the fields are not read or kept. */
if ($act === 'login_done') { header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store'); header('Location: ./', true, 303); exit; }
areas_migrate(); cats_migrate(); school_staff_seed(); land_addr_fill(); life_fee_fix(); // one-time data updates, before anything is read

switch ($act) {

case 'status':
    out(['ok' => true, 'needsSetup' => count(hread('users')) === 0, 'now' => date('Y-m-d')]);

case 'setup': {
    if (count(hread('users')) > 0) fail('সেটআপ আগেই সম্পন্ন হয়েছে।');
    if ($s = login_blocked('hisab-setup')) fail('বারবার ভুল হয়েছে। ' . bn_digits((string)ceil($s / 60)) . ' মিনিট পর চেষ্টা করুন।', 429);
    if (!password_verify(str_in($IN, 'key'), SETUP_KEY_HASH)) { login_failed('hisab-setup'); fail('সেটআপ কী সঠিক নয়। ওয়েবসাইট সেটআপের সময় যে কী দেওয়া হয়েছিল সেটা দিন।'); }
    $un = mb_strtolower(str_in($IN, 'username', 40)); $nm = str_in($IN, 'name', 80); $pw = (string)($IN['password'] ?? '');
    if (!preg_match('/^[a-z0-9_.]{3,40}$/', $un)) fail('ইউজার আইডি ইংরেজি ছোট হাতের অক্ষর বা সংখ্যায় দিন (৩ অক্ষরের বেশি)।');
    if (mb_strlen($pw) < 8) fail('পাসওয়ার্ড অন্তত ৮ অক্ষর হতে হবে।');
    $u = ['id' => new_id(), 'username' => $un, 'name' => $nm ?: 'গুরুদেব', 'role' => 'admin', 'hash' => password_hash($pw, PASSWORD_DEFAULT), 'active' => true, 'created' => date('Y-m-d')];
    hmutate('users', function (&$us) use ($u) { $us[] = $u; });
    hwrite('areas', AREAS_DEFAULT);
    audit($u, 'অ্যাডমিন অ্যাকাউন্ট তৈরি');
    out(['ok' => true, 'token' => issue_token($u), 'user' => public_user($u)]);
}

case 'login': {
    $un = mb_strtolower(str_in($IN, 'username', 40)); $pw = (string)($IN['password'] ?? '');
    if ($s = login_blocked("hisab:$un")) fail('বারবার ভুল পাসওয়ার্ড দেওয়া হয়েছে। ' . bn_digits((string)ceil($s / 60)) . ' মিনিট পর চেষ্টা করুন।', 429);
    foreach (hread('users') as $u) {
        if ($u['username'] === $un && password_verify($pw, $u['hash'])) {
            if (!($u['active'] ?? true)) fail('এই অ্যাকাউন্ট বন্ধ করা হয়েছে। অ্যাডমিনের সাথে যোগাযোগ করুন।', 403);
            login_ok("hisab:$un");
            audit($u, 'লগইন');
            out(['ok' => true, 'token' => issue_token($u), 'user' => public_user($u)]);
        }
    }
    login_failed("hisab:$un");
    fail('ইউজার আইডি বা পাসওয়ার্ড সঠিক নয়।', 401);
}

case 'device_enroll': {
    $u = auth();
    $secret = bin2hex(random_bytes(32));
    hmutate('devices', function (&$d) use ($u, $secret) {
        foreach ($d as $k => $v) if (($v['seen'] ?? 0) < time() - DEVICE_DAYS * 86400) unset($d[$k]);
        $mine = array_filter($d, fn($v) => $v['uid'] === $u['id']);
        uasort($mine, fn($a, $b) => $a['seen'] <=> $b['seen']);
        while (count($mine) >= 3) { unset($d[array_key_first($mine)]); array_shift($mine); }  // at most 3 phones per user
        $d[hash('sha256', $secret)] = ['uid' => $u['id'], 'created' => time(), 'seen' => time()];
    });
    audit($u, 'আঙুলের ছাপে লগইন চালু (এই ফোন)');
    out(['ok' => true, 'secret' => $secret]);
}
case 'device_login': {
    $secret = str_in($IN, 'secret', 100); $key = hash('sha256', $secret);
    if ($s = login_blocked('hisab-device')) fail('অনেকবার চেষ্টা হয়েছে। ' . bn_digits((string)ceil($s / 60)) . ' মিনিট পর আবার চেষ্টা করুন।', 429);
    $d = hread('devices')[$key] ?? null;
    if (!$d || ($d['seen'] ?? 0) < time() - DEVICE_DAYS * 86400) { login_failed('hisab-device'); fail('এই ফোনের আঙুলের ছাপের লগইন আর চালু নেই। পাসওয়ার্ড দিয়ে লগইন করুন।', 401); }
    foreach (hread('users') as $u) if ($u['id'] === $d['uid']) {
        if (!($u['active'] ?? true)) fail('এই অ্যাকাউন্ট বন্ধ করা হয়েছে। অ্যাডমিনের সাথে যোগাযোগ করুন।', 403);
        hmutate('devices', function (&$all) use ($key) { if (isset($all[$key])) $all[$key]['seen'] = time(); });
        audit($u, 'লগইন (আঙুলের ছাপ)');
        out(['ok' => true, 'token' => issue_token($u), 'user' => public_user($u)]);
    }
    fail('এই ফোনের আঙুলের ছাপের লগইন আর চালু নেই। পাসওয়ার্ড দিয়ে লগইন করুন।', 401);
}

case 'logout': {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $tok = str_starts_with($h, 'Bearer ') ? substr($h, 7) : '';
    if ($tok) hmutate('tokens', function (&$t) use ($tok) { unset($t[hash('sha256', $tok)]); });
    out(['ok' => true]);
}

case 'load': {
    $u = auth();
    $isAdmin = $u['role'] === 'admin';
    $y = (int)date('Y');
    $ledger = [];
    /* the current year is always sent; older years only when the app asks for them (a report or an old date) */
    $want = array_values(array_filter(explode(',', str_in($IN, 'years', 80)), fn($v) => preg_match('/^\d{4}$/', $v) && (int)$v < $y));
    $full = array_values(array_unique(array_merge([(string)$y], $want)));
    if (file_exists(hdir() . '/ledger-' . ($y + 1) . '.json')) $full[] = (string)($y + 1);
    if ($isAdmin) {
        foreach ($full as $yy) $ledger = array_merge($ledger, hread("ledger-$yy"));
        if (!in_array((string)($y - 1), $full, true)) {
            $from = date('Y-m-d', strtotime('-45 days'));
            foreach (hread('ledger-' . ($y - 1)) as $r) if ($r['date'] >= $from) $ledger[] = $r;
        }
    } else {
        $from = date('Y-m-d', strtotime('-45 days'));
        foreach (array_unique([$y - 1, $y]) as $yy) foreach (hread("ledger-$yy") as $r) if ($r['date'] >= $from && empty($r['deleted']) && $r['by'] === $u['id']) { unset($r['history']); $ledger[] = $r; }
    }
    $people = hread('people');
    if (!$isAdmin) $people = array_values(array_map(function ($p) { unset($p['history']); return $p; }, array_filter($people, fn($p) => empty($p['deleted']))));
    if (only_monthly($u)) $people = array_values(array_filter($people, fn($p) => $p['list'] === 'monthly'));
    /* জমার ঘর: this year and last year always, older years only when asked for */
    $keepFrom = (string)($y - 1);
    foreach ($people as &$pp) {
        if (empty($pp['paid'])) continue;
        foreach ($pp['paid'] as $mm => $_) { $py = substr((string)$mm, 0, 4); if ($py < $keepFrom && !in_array($py, $full, true)) unset($pp['paid'][$mm]); }
    }
    unset($pp);
    $names = [];
    foreach (hread('users') as $x) $names[$x['id']] = $x['name'];
    $c = sms_cfg();
    out(['ok' => true, 'user' => public_user($u), 'today' => date('Y-m-d'), 'areas' => areas_list(), 'cats' => cats_list(),
         'ledger' => $ledger, 'people' => $people, 'names' => $names, 'loaded' => $full, 'years' => $isAdmin ? year_sums() : new stdClass(),
         'sms' => ['enabled' => (bool)$c['enabled'], 'auto' => (bool)$c['auto'], 'template' => $c['template']]]);
}

/* ----- ledger (আয়-ব্যয়) ----- */
case 'ledger_add': {
    $u = auth();
    $kind = str_in($IN, 'kind');
    if (!isset(KINDS[$kind])) fail('এন্ট্রির ধরন ঠিক নেই।');
    if (only_monthly($u) && ($kind !== 'income' || str_in($IN, 'category', 80) !== CAT_FIXED || str_in($IN, 'personId', 20) === '' || str_in($IN, 'month', 7) === ''))
        fail('আপনার অ্যাকাউন্ট থেকে শুধু মাসিক প্রণামী জমা নেওয়া যায়।', 403);
    $date = str_in($IN, 'date', 10);
    if (!valid_date($date)) fail('তারিখ ঠিক নেই।');
    if ($u['role'] !== 'admin' && ($date > date('Y-m-d') || $date < date('Y-m-d', strtotime('-7 days')))) fail('আজ থেকে ৭ দিনের পুরনো বা ভবিষ্যতের তারিখে এন্ট্রি দিতে অ্যাডমিন লাগবে।');
    $mobRaw = str_in($IN, 'mobile', 20);
    $mobile = $kind === 'income' ? norm_mobile($mobRaw) : '';
    if ($kind === 'income' && $mobRaw !== '' && $mobile === '') fail('মোবাইল নম্বর ঠিক নেই। ১১ অঙ্কের নম্বর দিন (01XXXXXXXXX)।');
    $project = $kind === 'construction' ? str_in($IN, 'project', 100) : '';
    if ($kind === 'construction' && $project === '') fail('নির্মাণ খরচের জন্য প্রকল্পের নাম লিখুন।');
    $rec = ['id' => new_id(), 'date' => $date, 'kind' => $kind, 'category' => str_in($IN, 'category', 80), 'amount' => amount_in($IN),
        'name' => str_in($IN, 'name', 100), 'mobile' => $mobile, 'address' => $kind === 'income' ? str_in($IN, 'address', 200) : '',
        'project' => $project, 'ref' => str_in($IN, 'ref', 40), 'mode' => str_in($IN, 'mode', 30), 'note' => str_in($IN, 'note', 300),
        'personId' => str_in($IN, 'personId', 20), 'month' => str_in($IN, 'month', 7),
        'by' => $u['id'], 'createdAt' => date('Y-m-d H:i:s'), 'sms' => ['status' => 'pending']];
    $addLedger = function (array $rec) {
        return hmutate('ledger-' . substr($rec['date'], 0, 4), function (&$l) use ($rec) {
            $max = 0;
            foreach ($l as $r) if ($r['date'] === $rec['date'] && $r['kind'] === $rec['kind']) $max = max($max, (int)$r['serial']);
            $rec['serial'] = $max + 1;
            $l[] = $rec;
            return $rec;
        });
    };
    if ($rec['personId'] !== '') {
        /* প্রণামী for one month of a listed devotee: mark the month paid and add the ledger entry together */
        if ($kind !== 'income' || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $rec['month'])) fail('মাস ঠিক নেই।');
        $rec = hmutate('people', function (&$p) use (&$rec, $addLedger, $u) {
            foreach ($p as &$x) if ($x['id'] === $rec['personId'] && empty($x['deleted'])) {
                if ($x['list'] !== 'monthly') fail('এই তালিকায় মাসিক জমা নেওয়া হয় না।');
                if (!empty($x['paid'][$rec['month']])) fail('এই মাসের প্রণামী আগেই জমা হয়েছে।');
                $rec['name'] = $rec['name'] ?: $x['name']; $rec['mobile'] = $rec['mobile'] ?: $x['mobile']; $rec['address'] = $rec['address'] ?: $x['address'];
                $saved = $addLedger($rec);
                $x['paid'][$rec['month']] = ['amount' => $saved['amount'], 'date' => $saved['date'], 'entry' => $saved['id'], 'by' => $u['id']];
                return $saved;
            }
            fail('তালিকায় এই নাম পাওয়া যায়নি।', 404);
        });
    } else {
        $rec = $addLedger($rec);
    }
    audit($u, 'এন্ট্রি যোগ', ['id' => $rec['id'], 'amount' => $rec['amount'], 'kind' => $kind]);
    $smsInfo = null;
    if ($kind === 'income' && $mobile && sms_cfg()['auto'] && sms_cfg()['enabled']) { [$s] = sms_flush($u, $date, $rec['id']); $smsInfo = $s ? 'sent' : 'failed'; }
    out(['ok' => true, 'entry' => $rec, 'sms' => $smsInfo]);
}

case 'ledger_update': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20); $year = str_in($IN, 'year', 4);
    if (!preg_match('/^\d{4}$/', $year)) fail('বছর ঠিক নেই।');
    $patch = ['category' => str_in($IN, 'category', 80), 'amount' => amount_in($IN), 'name' => str_in($IN, 'name', 100),
        'address' => str_in($IN, 'address', 200), 'project' => str_in($IN, 'project', 100), 'ref' => str_in($IN, 'ref', 40),
        'mode' => str_in($IN, 'mode', 30), 'note' => str_in($IN, 'note', 300)];
    $mobRaw = str_in($IN, 'mobile', 20);
    $patch['mobile'] = norm_mobile($mobRaw);
    if ($mobRaw !== '' && $patch['mobile'] === '') fail('মোবাইল নম্বর ঠিক নেই।');
    /* হিসাবের তারিখ can be corrected (money taken one day, entered the next): the entry moves to that day,
       gets the next ক্রমিক there, and goes to the other year's file if the year changes */
    $newDate = str_in($IN, 'date', 10);
    if ($newDate !== '' && !valid_date($newDate)) fail('তারিখ ঠিক নেই।');
    if ($newDate !== '' && $newDate > date('Y-m-d')) fail('ভবিষ্যতের তারিখ দেওয়া যাবে না।');
    $moved = null;
    $done = hmutate("ledger-$year", function (&$l) use ($id, $patch, $u, $newDate, &$moved) {
        foreach ($l as $k => &$r) if ($r['id'] === $id) {
            $old = $r; unset($old['history']);
            $r['history'][] = $old + ['changedAt' => date('Y-m-d H:i:s'), 'changedBy' => $u['id']];
            $r = array_merge($r, $patch);
            if ($newDate !== '' && $newDate !== $r['date']) {
                $r['date'] = $newDate;
                if (substr($newDate, 0, 4) === substr($old['date'], 0, 4)) {
                    $max = 0; foreach ($l as $o) if ($o['id'] !== $id && $o['date'] === $newDate && $o['kind'] === $r['kind']) $max = max($max, (int)$o['serial']);
                    $r['serial'] = $max + 1;
                } else { $moved = $r; unset($r); unset($l[$k]); $l = array_values($l); return $moved + ['personId' => '', 'month' => '']; }
            }
            return $r + ['personId' => '', 'month' => ''];
        }
        return false;
    });
    if (!$done) fail('এন্ট্রি পাওয়া যায়নি।', 404);
    if ($moved) hmutate('ledger-' . substr($moved['date'], 0, 4), function (&$l) use ($moved) {
        $max = 0; foreach ($l as $o) if ($o['date'] === $moved['date'] && $o['kind'] === $moved['kind']) $max = max($max, (int)$o['serial']);
        $moved['serial'] = $max + 1; $l[] = $moved;
    });
    if (is_array($done) && !empty($done['lifeOf']))
        hmutate('people', function (&$p) use ($done) { foreach ($p as &$x) if ($x['id'] === $done['lifeOf'] && ($x['feePaid']['entry'] ?? '') === $done['id']) $x['feePaid'] = array_merge($x['feePaid'], ['amount' => $done['amount'], 'date' => $done['date']]); });
    if (is_array($done) && $done['personId'] !== '' && $done['month'] !== '')
        hmutate('people', function (&$p) use ($done) { foreach ($p as &$x) if ($x['id'] === $done['personId'] && ($x['paid'][$done['month']]['entry'] ?? '') === $done['id']) $x['paid'][$done['month']] = array_merge($x['paid'][$done['month']], ['amount' => $done['amount'], 'date' => $done['date']]); });
    if (is_array($done)) { school_salary_sync($done, 'update'); booking_pay_sync($done, 'update'); }
    audit($u, 'এন্ট্রি সম্পাদনা', ['id' => $id]);
    out(['ok' => true]);
}

case 'ledger_delete':
case 'ledger_restore': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20); $year = str_in($IN, 'year', 4); $reason = str_in($IN, 'reason', 200);
    if (!preg_match('/^\d{4}$/', $year)) fail('বছর ঠিক নেই।');
    if ($act === 'ledger_delete' && $reason === '') fail('মুছে ফেলার কারণ লিখুন।');
    $done = hmutate("ledger-$year", function (&$l) use ($id, $act, $reason, $u) {
        foreach ($l as &$r) if ($r['id'] === $id) {
            if ($act === 'ledger_delete') { $r['deleted'] = true; $r['deletedAt'] = date('Y-m-d H:i:s'); $r['deletedBy'] = $u['id']; $r['deleteReason'] = $reason; }
            else unset($r['deleted'], $r['deletedAt'], $r['deletedBy'], $r['deleteReason']);
            return $r + ['personId' => '', 'month' => ''];
        }
        return false;
    });
    if (!$done) fail('এন্ট্রি পাওয়া যায়নি।', 404);
    if (is_array($done) && !empty($done['lifeOf'])) {
        hmutate('people', function (&$p) use ($done, $act) {
            foreach ($p as &$x) if ($x['id'] === $done['lifeOf']) {
                if ($act === 'ledger_delete') unset($x['feePaid']);
                else $x['feePaid'] = ['entry' => $done['id'], 'date' => $done['date'], 'amount' => $done['amount']];
            }
        });
    }
    if (is_array($done) && $done['personId'] !== '' && $done['month'] !== '') {
        hmutate('people', function (&$p) use ($done, $act, $u) {
            foreach ($p as &$x) if ($x['id'] === $done['personId']) {
                if ($act === 'ledger_delete') { if (($x['paid'][$done['month']]['entry'] ?? '') === $done['id']) unset($x['paid'][$done['month']]); }
                elseif (empty($x['paid'][$done['month']])) $x['paid'][$done['month']] = ['amount' => $done['amount'], 'date' => $done['date'], 'entry' => $done['id'], 'by' => $done['by']];
            }
        });
    }
    if (is_array($done)) { school_salary_sync($done, $act === 'ledger_delete' ? 'delete' : 'restore'); booking_pay_sync($done, $act === 'ledger_delete' ? 'delete' : 'restore'); }
    audit($u, $act === 'ledger_delete' ? 'এন্ট্রি মুছে ফেলা' : 'এন্ট্রি ফিরিয়ে আনা', ['id' => $id, 'reason' => $reason]);
    out(['ok' => true]);
}

/* ----- lists: monthly pranami / land donors / life members ----- */
case 'people_add':
case 'people_update': {
    $u = auth($act === 'people_update');
    $list = str_in($IN, 'list');
    if (!isset(LISTS[$list])) fail('তালিকা ঠিক নেই।');
    if (only_monthly($u) && $list !== 'monthly') fail('আপনার অ্যাকাউন্ট থেকে শুধু মাসিক প্রণামীর তালিকায় কাজ করা যায়।', 403);
    $name = str_in($IN, 'name', 100);
    if ($name === '') fail('নাম লিখুন।');
    $mobRaw = str_in($IN, 'mobile', 20); $mobile = norm_mobile($mobRaw);
    if ($mobRaw !== '' && $mobile === '') fail('মোবাইল নম্বর ঠিক নেই। ১১ অঙ্কের নম্বর দিন (01XXXXXXXXX)।');
    $area = str_in($IN, 'area', 60);
    if ($list === 'monthly' && $area === '') fail('এলাকা (থানা) বেছে নিন।');
    $fields = ['list' => $list, 'area' => $area, 'name' => $name, 'address' => str_in($IN, 'address', 200), 'mobile' => $mobile,
        'amount' => amount_in($IN, 'amount', $list !== 'land'), 'land' => land_bn(str_in($IN, 'land', 60)), 'details' => land_bn(str_in($IN, 'details', 300)),
        'date' => valid_date(str_in($IN, 'date', 10)) ? str_in($IN, 'date', 10) : '', 'memberNo' => str_in($IN, 'memberNo', 30), 'note' => str_in($IN, 'note', 300)];
    if ($act === 'people_add') {
        $rec = ['id' => new_id()] + $fields + ['by' => $u['id'], 'createdAt' => date('Y-m-d H:i:s')];
        $fee = $list === 'life' ? str_in($IN, 'fee', 10) : '';
        if ($list === 'life' && !in_array($fee, ['now', 'old'], true)) fail('সদস্য ফি আজ জমা নিচ্ছেন, নাকি আগেই পরিশোধিত, বেছে নিন।');
        $rec['feeStatus'] = $fee; // now = taken today and added to income, old = paid before the app
        $entry = null;
        if ($fee === 'now') {
            $entry = ledger_insert(['id' => new_id(), 'date' => date('Y-m-d'), 'kind' => 'income', 'category' => 'আজীবন সদস্য ফি', 'amount' => $fields['amount'],
                'name' => $name, 'mobile' => $mobile, 'address' => $fields['address'], 'project' => '', 'ref' => str_in($IN, 'ref', 40), 'mode' => str_in($IN, 'mode', 30),
                'note' => 'আজীবন সদস্য' . ($fields['memberNo'] !== '' ? ' নং ' . $fields['memberNo'] : ''), 'personId' => '', 'month' => '', 'lifeOf' => $rec['id'],
                'by' => $u['id'], 'createdAt' => date('Y-m-d H:i:s'), 'sms' => ['status' => 'pending']]);
            $rec['feePaid'] = ['entry' => $entry['id'], 'date' => $entry['date'], 'amount' => $entry['amount']];
        }
        $rec = hmutate('people', function (&$p) use ($rec) {
            if (in_array($rec['list'], ['land', 'monthly'], true) && $rec['memberNo'] === '') $rec['memberNo'] = land_next_sn($p, $rec['list'], $rec['area'] ?? '');
            $p[] = $rec; return $rec;
        });
        audit($u, LISTS[$list] . ' যোগ', ['id' => $rec['id'], 'name' => $name] + ($entry ? ['amount' => $entry['amount']] : []));
        $smsInfo = null;
        if ($entry && $mobile && sms_cfg()['auto'] && sms_cfg()['enabled']) { [$s] = sms_flush($u, $entry['date'], $entry['id']); $smsInfo = $s ? 'sent' : 'failed'; }
        out(['ok' => true, 'person' => $rec, 'entry' => $entry, 'sms' => $smsInfo]);
    }
    $id = str_in($IN, 'id', 20);
    $done = hmutate('people', function (&$p) use ($id, $fields, $u) {
        foreach ($p as &$r) if ($r['id'] === $id) { $old = $r; unset($old['history']); $r['history'][] = $old + ['changedAt' => date('Y-m-d H:i:s'), 'changedBy' => $u['id']]; $r = array_merge($r, $fields); return true; }
        return false;
    });
    if (!$done) fail('তথ্য পাওয়া যায়নি।', 404);
    audit($u, LISTS[$list] . ' সম্পাদনা', ['id' => $id]);
    out(['ok' => true]);
}

case 'people_import': {
    /* admin brings in an existing list (e.g. from the old system) in one go; rows already imported are skipped */
    $u = auth(true);
    $list = str_in($IN, 'list');
    if (!isset(LISTS[$list])) fail('তালিকা ঠিক নেই।');
    $rows = $IN['rows'] ?? null;
    if (!is_array($rows) || !$rows) fail('ফাইলে কোনো সারি পাওয়া যায়নি।');
    if (count($rows) > 3000) fail('একবারে সর্বোচ্চ ৩০০০ জন ইমপোর্ট করা যায়।');
    $areas = areas_list();
    $res = hmutate('people', function (&$p) use ($rows, $list, $u, $areas) {
        $have = []; $haveName = []; $haveOld = [];
        foreach ($p as $k => $x) if ($x['list'] === $list && empty($x['deleted'])) foreach (old_ids($x) as $o) $haveOld[$o] = $k;
        $byNo = [];
        foreach ($p as $k => $x) if ($x['list'] === $list && empty($x['deleted']) && ($x['memberNo'] ?? '') !== '') $byNo[$x['memberNo']][] = $k;
        /* the monthly register has a few serials shared by two different people, so there a match also needs the same name */
        $same = fn($k, string $name) => $list !== 'monthly' || (is_int($k) ? ($p[$k]['name'] ?? '') : (string)$k) === $name;
        $updated = 0;
        foreach ($p as $x) if ($x['list'] === $list && empty($x['deleted'])) { if (($x['memberNo'] ?? '') !== '') $have[$x['memberNo'] . '|' . $x['name']] = 1; $haveName[$x['name'] . '|' . $x['mobile']] = 1; }
        $added = 0; $skipped = 0; $badMobile = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $get = fn($k, $n = 200) => mb_substr(trim((string)($r[$k] ?? '')), 0, $n);
            $name = $get('name', 100);
            if ($name === '') continue;
            $no = $get('memberNo', 30);
            $mob = norm_mobile($get('mobile', 20));
            if ($get('mobile', 20) !== '' && $mob === '') $badMobile[] = $name;
            $olds = old_ids(['memberNo' => $no, 'note' => $get('note', 300)]);
            $hit = null;
            foreach ($olds as $o) if (isset($haveOld[$o]) && is_int($haveOld[$o]) && $same($haveOld[$o], $name)) { $hit = $haveOld[$o]; break; }
            if ($hit === null && $no !== '') foreach ($byNo[$no] ?? [] as $k) if ($same($k, $name)) { $hit = $k; break; }
            if ($hit !== null || ($no !== '' && isset($have[$no . '|' . $name])) || ($no === '' && isset($haveName[$name . '|' . $mob])) || array_filter($olds, fn($o) => isset($haveOld[$o]) && $same($haveOld[$o], $name))) {
                /* already in the list: only fill details that are still empty, never overwrite */
                if ($hit !== null) {
                    $fill = ['address' => $get('address'), 'mobile' => $mob, 'land' => land_bn($get('land', 60)), 'details' => land_bn($get('details', 300)), 'area' => short_area($get('area', 60))];
                    $ch = false;
                    foreach ($fill as $f => $v) if ($v !== '' && trim((string)($p[$hit][$f] ?? '')) === '') { $p[$hit][$f] = $v; $ch = true; }
                    if ($ch) { $updated++; continue; }
                }
                $skipped++; continue;
            }
            foreach ($olds as $o) $haveOld[$o] = $list === 'monthly' ? $name : 1;
            $area = short_area($get('area', 60));
            if ($list === 'monthly' && !in_array($area, $areas, true)) $area = 'অন্যান্য';
            $amt = (float)strtr(str_replace(',', '', $get('amount', 20)), ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9']);
            $d = $get('date', 10);
            $p[] = ['id' => new_id(), 'list' => $list, 'area' => $area, 'name' => $name, 'address' => $get('address'), 'mobile' => $mob,
                'amount' => max(0, round($amt, 2)), 'land' => land_bn($get('land', 60)), 'details' => land_bn($get('details', 300)),
                'date' => valid_date($d) ? $d : '', 'memberNo' => $no, 'note' => $get('note', 300),
                'feeStatus' => $list === 'life' ? 'old' : '', 'imported' => true, 'by' => $u['id'], 'createdAt' => date('Y-m-d H:i:s')];
            if ($no !== '') $have[$no . '|' . $name] = 1; else $haveName[$name . '|' . $mob] = 1;
            $added++;
        }
        return [$added, $skipped, $badMobile, $updated];
    });
    audit($u, LISTS[$list] . ' ইমপোর্ট', ['count' => $res[0], 'skipped' => $res[1], 'updated' => $res[3]]);
    out(['ok' => true, 'added' => $res[0], 'skipped' => $res[1], 'badMobile' => $res[2], 'updated' => $res[3]]);
}

case 'land_renumber': {
    /* gives every land donor a clean S/N 001, 002, ... in the current order; an old LD-xxxxx id is kept in the note */
    $u = auth(true);
    $n = hmutate('people', function (&$p) {
        $idx = [];
        foreach ($p as $k => $x) if ($x['list'] === 'land' && empty($x['deleted'])) $idx[] = $k;
        $num = fn($x) => (int)preg_replace('/\D/', '', (string)($x['memberNo'] ?? '')) ?: PHP_INT_MAX;
        usort($idx, fn($a, $b) => [$num($p[$a]), $p[$a]['createdAt'] ?? ''] <=> [$num($p[$b]), $p[$b]['createdAt'] ?? '']);
        foreach ($idx as $i => $k) {
            $old = (string)($p[$k]['memberNo'] ?? '');
            if (preg_match('/^LD-\d+$/', $old) && !str_contains((string)$p[$k]['note'], $old)) $p[$k]['note'] = trim('পুরনো আইডি ' . $old . '; ' . $p[$k]['note'], '; ');
            $p[$k]['memberNo'] = str_pad((string)($i + 1), 3, '0', STR_PAD_LEFT);
        }
        return count($idx);
    });
    audit($u, 'ভূমিদাতাদের S/N নতুন করে সাজানো', ['count' => $n]);
    out(['ok' => true, 'count' => $n]);
}

case 'people_delete':
case 'people_restore': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20); $reason = str_in($IN, 'reason', 200);
    if ($act === 'people_delete' && $reason === '') fail('মুছে ফেলার কারণ লিখুন।');
    $done = hmutate('people', function (&$p) use ($id, $act, $reason, $u) {
        foreach ($p as &$r) if ($r['id'] === $id) {
            if ($act === 'people_delete') { $r['deleted'] = true; $r['deletedAt'] = date('Y-m-d H:i:s'); $r['deletedBy'] = $u['id']; $r['deleteReason'] = $reason; }
            else unset($r['deleted'], $r['deletedAt'], $r['deletedBy'], $r['deleteReason']);
            return true;
        }
        return false;
    });
    if (!$done) fail('তথ্য পাওয়া যায়নি।', 404);
    audit($u, $act === 'people_delete' ? 'তালিকা থেকে মুছে ফেলা' : 'তালিকায় ফিরিয়ে আনা', ['id' => $id, 'reason' => $reason]);
    out(['ok' => true]);
}

case 'area_rename':
case 'area_delete': {
    $u = auth(true);
    $old = str_in($IN, 'old', 60); $new = str_in($IN, 'name', 60);
    if ($old === 'অন্যান্য') fail('"অন্যান্য" এলাকা বদলানো বা মোছা যায় না।');
    if (!in_array($old, areas_list(), true)) fail('এলাকা পাওয়া যায়নি।', 404);
    if ($act === 'area_rename') {
        if ($new === '' || $new === 'অন্যান্য') fail('নতুন নাম লিখুন।');
        if (in_array($new, areas_list(), true)) fail('এই নামে এলাকা আগেই আছে।');
        hmutate('areas', function (&$a) use ($old, $new) { foreach ($a as &$x) if ($x === $old) $x = $new; }, AREAS_DEFAULT);
        hmutate('people', function (&$p) use ($old, $new) { foreach ($p as &$x) if (($x['area'] ?? '') === $old) $x['area'] = $new; });
        audit($u, 'এলাকার নাম বদল', ['name' => "$old → $new"]);
    } else {
        $n = count(array_filter(hread('people'), fn($x) => empty($x['deleted']) && ($x['area'] ?? '') === $old));
        if ($n > 0) fail("এই এলাকায় এখনো " . bn_digits((string)$n) . " জন আছেন। আগে তাঁদের অন্য এলাকায় সরান, অথবা এলাকার নাম বদলান।");
        hmutate('areas', function (&$a) use ($old) { $a = array_values(array_filter($a, fn($x) => $x !== $old)); }, AREAS_DEFAULT);
        audit($u, 'এলাকা মুছে ফেলা', ['name' => $old]);
    }
    out(['ok' => true, 'areas' => areas_list()]);
}

/* ----- categories (খাত) ----- */
case 'cat_add':
case 'cat_remove':
case 'cat_move': {
    $u = auth(true);
    $kind = str_in($IN, 'kind'); $name = str_in($IN, 'name', 80);
    if (!isset(KINDS[$kind])) fail('ধরন ঠিক নেই।');
    if ($name === '') fail('খাতের নাম লিখুন।');
    if ($act === 'cat_remove' && $name === CAT_FIXED) fail('"মাসিক প্রণামী" খাতটি ১২ মাসের হিসাবে লাগে, তাই মোছা যায় না।');
    $c = cats_list();
    if ($act === 'cat_add') { if (in_array($name, $c[$kind], true)) fail('এই খাত আগেই আছে।'); $c[$kind][] = $name; }
    elseif ($act === 'cat_remove') { if (!in_array($name, $c[$kind], true)) fail('এই খাত পাওয়া যায়নি।'); $c[$kind] = array_values(array_filter($c[$kind], fn($x) => $x !== $name)); }
    else { $i = array_search($name, $c[$kind], true); if ($i !== false && $i > 0) { [$c[$kind][$i - 1], $c[$kind][$i]] = [$c[$kind][$i], $c[$kind][$i - 1]]; } }
    if (!$c[$kind]) fail('অন্তত একটি খাত রাখতে হবে।');
    hwrite('categories', $c);
    if ($act !== 'cat_move') audit($u, $act === 'cat_add' ? 'খাত যোগ' : 'খাত সরানো', ['name' => KINDS[$kind] . ': ' . $name]);
    out(['ok' => true, 'cats' => cats_list()]);
}

case 'area_add': {
    $u = auth(true);
    $n = str_in($IN, 'name', 60);
    if ($n === '') fail('এলাকার নাম লিখুন।');
    hmutate('areas', function (&$a) use ($n) { if (!in_array($n, $a, true)) $a[] = $n; }, AREAS_DEFAULT);
    audit($u, 'এলাকা যোগ', ['name' => $n]);
    out(['ok' => true, 'areas' => areas_list()]);
}

/* ----- SMS ----- */
case 'sms_day': {
    $u = auth();
    $date = str_in($IN, 'date', 10);
    if (!valid_date($date)) fail('তারিখ ঠিক নেই।');
    [$s, $f] = sms_flush($u, $date);
    out(['ok' => true, 'sent' => $s, 'failed' => $f]);
}
case 'sms_get': { auth(true); out(['ok' => true, 'cfg' => sms_cfg()]); }
case 'sms_set': {
    $u = auth(true);
    $c = ['enabled' => !empty($IN['enabled']), 'auto' => !empty($IN['auto']), 'method' => strtoupper(str_in($IN, 'method', 4)) === 'POST' ? 'POST' : 'GET',
        'url' => str_in($IN, 'url', 300), 'params' => str_in($IN, 'params', 1000), 'success' => str_in($IN, 'success', 60),
        'number_format' => str_in($IN, 'number_format', 3) === '0' ? '0' : '880', 'template' => str_in($IN, 'template', 400)];
    if ($c['url'] !== '' && !preg_match('#^https?://#', $c['url'])) fail('API লিংক http:// বা https:// দিয়ে শুরু হতে হবে।');
    if ($c['template'] === '') fail('বার্তার নমুনা খালি রাখা যাবে না।');
    hwrite('sms', $c);
    audit($u, 'SMS সেটিংস বদল');
    out(['ok' => true]);
}
case 'sms_test': {
    $u = auth(true);
    $m = norm_mobile(str_in($IN, 'mobile', 20));
    if (!$m) fail('মোবাইল নম্বর ঠিক নেই।');
    $c = sms_cfg(); $c['enabled'] = true;
    [$ok, $info] = sms_send($m, 'বাসুদেব যোগাশ্রম হিসাব অ্যাপ থেকে পরীক্ষামূলক SMS। জয় গুরু।', $c);
    audit($u, 'পরীক্ষামূলক SMS', ['ok' => $ok]);
    out(['ok' => true, 'sent' => $ok, 'info' => $info]);
}

/* ----- users (admin) ----- */
case 'users': { auth(true); out(['ok' => true, 'users' => array_map('public_user', hread('users')), 'max' => MAX_USERS]); }
case 'user_add': {
    $u = auth(true);
    $un = mb_strtolower(str_in($IN, 'username', 40)); $nm = str_in($IN, 'name', 80); $pw = (string)($IN['password'] ?? '');
    if (!preg_match('/^[a-z0-9_.]{3,40}$/', $un)) fail('ইউজার আইডি ইংরেজি ছোট হাতের অক্ষর বা সংখ্যায় দিন (৩ অক্ষরের বেশি)।');
    if ($nm === '') fail('নাম লিখুন।');
    if (mb_strlen($pw) < 6) fail('পাসওয়ার্ড অন্তত ৬ অক্ষর হতে হবে।');
    $scope = str_in($IN, 'scope', 10) === 'monthly' ? 'monthly' : '';
    hmutate('users', function (&$us) use ($un, $nm, $pw, $scope) {
        $n = 0;
        foreach ($us as $x) { if ($x['username'] === $un) fail('এই ইউজার আইডি আগেই আছে।'); if ($x['role'] === 'user' && ($x['active'] ?? true)) $n++; }
        if ($n >= MAX_USERS) fail('সর্বোচ্চ ' . bn_digits((string)MAX_USERS) . ' জন ইউজার রাখা যায়। কাউকে বন্ধ করে তারপর নতুন যোগ করুন।');
        $us[] = ['id' => new_id(), 'username' => $un, 'name' => $nm, 'role' => 'user', 'scope' => $scope, 'hash' => password_hash($pw, PASSWORD_DEFAULT), 'active' => true, 'created' => date('Y-m-d')];
    });
    audit($u, 'ইউজার যোগ', ['username' => $un] + ($scope ? ['scope' => 'শুধু মাসিক প্রণামী'] : []));
    out(['ok' => true]);
}
case 'user_scope': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20); $scope = str_in($IN, 'scope', 10) === 'monthly' ? 'monthly' : '';
    hmutate('users', function (&$us) use ($id, $scope) {
        foreach ($us as &$x) if ($x['id'] === $id) { if ($x['role'] === 'admin') fail('অ্যাডমিনের জন্য এটা প্রযোজ্য নয়।'); $x['scope'] = $scope; return; }
        fail('ইউজার পাওয়া যায়নি।', 404);
    });
    drop_tokens_of($id);
    audit($u, $scope ? 'ইউজারকে শুধু মাসিক প্রণামীতে সীমিত করা' : 'ইউজারকে সব ট্যাব দেওয়া', ['id' => $id]);
    out(['ok' => true]);
}
case 'user_update':
case 'user_role': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20);
    $un = mb_strtolower(str_in($IN, 'username', 40)); $nm = str_in($IN, 'name', 80); $role = str_in($IN, 'role', 10);
    if ($act === 'user_update') {
        if ($nm === '') fail('নাম লিখুন।');
        if (!preg_match('/^[a-z0-9_.]{3,40}$/', $un)) fail('ইউজার আইডি ইংরেজি ছোট হাতের অক্ষর বা সংখ্যায় দিন (৩ অক্ষরের বেশি)।');
    } elseif (!in_array($role, ['admin', 'user'], true)) fail('ভূমিকা ঠিক নেই।');
    hmutate('users', function (&$us) use ($id, $act, $un, $nm, $role, $u) {
        if ($act === 'user_update') foreach ($us as $x) if ($x['username'] === $un && $x['id'] !== $id) fail('এই ইউজার আইডি অন্য কেউ ব্যবহার করছেন।');
        if ($act === 'user_role') {
            $admins = 0; $usersActive = 0;
            foreach ($us as $x) { if ($x['role'] === 'admin' && ($x['active'] ?? true)) $admins++; if ($x['role'] === 'user' && ($x['active'] ?? true)) $usersActive++; }
            if ($role === 'user' && $id === $u['id'] && $admins <= 1) fail('অন্তত একজন অ্যাডমিন থাকতে হবে। আগে অন্য কাউকে অ্যাডমিন করুন।');
            if ($role === 'user' && $usersActive >= MAX_USERS) fail('ইউজারের সংখ্যা পূর্ণ, তাই অ্যাডমিন থেকে ইউজার করা যাচ্ছে না।');
        }
        foreach ($us as &$x) if ($x['id'] === $id) {
            if ($act === 'user_update') { $x['name'] = $nm; $x['username'] = $un; } else $x['role'] = $role;
            return;
        }
        fail('ইউজার পাওয়া যায়নি।', 404);
    });
    if ($act === 'user_role') drop_tokens_of($id);
    audit($u, $act === 'user_update' ? 'ইউজারের নাম/আইডি বদল' : ($role === 'admin' ? 'অ্যাডমিন বানানো' : 'অ্যাডমিন থেকে সরানো'), ['id' => $id, 'name' => $nm ?: null]);
    out(['ok' => true]);
}

case 'user_reset':
case 'user_toggle': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20); $pw = (string)($IN['password'] ?? '');
    if ($act === 'user_reset' && mb_strlen($pw) < 6) fail('নতুন পাসওয়ার্ড অন্তত ৬ অক্ষর দিন।');
    if ($act === 'user_toggle' && $id === $u['id']) fail('নিজের অ্যাকাউন্ট বন্ধ করা যাবে না।');
    hmutate('users', function (&$us) use ($id, $act, $pw) {
        $active = 0;
        foreach ($us as $x) if ($x['role'] === 'user' && ($x['active'] ?? true)) $active++;
        foreach ($us as &$x) if ($x['id'] === $id) {
            if ($act === 'user_reset') $x['hash'] = password_hash($pw, PASSWORD_DEFAULT);
            else { if (!($x['active'] ?? true) && $x['role'] === 'user' && $active >= MAX_USERS) fail('সর্বোচ্চ ইউজার সংখ্যা পূর্ণ।'); $x['active'] = !($x['active'] ?? true); }
            return;
        }
        fail('ইউজার পাওয়া যায়নি।', 404);
    });
    drop_tokens_of($id); drop_devices_of($id);
    audit($u, $act === 'user_reset' ? 'পাসওয়ার্ড রিসেট' : 'ইউজার চালু/বন্ধ', ['id' => $id]);
    out(['ok' => true]);
}
case 'password': {
    $u = auth();
    if (!password_verify((string)($IN['old'] ?? ''), $u['hash'])) fail('বর্তমান পাসওয়ার্ড সঠিক নয়।');
    $new = (string)($IN['new'] ?? '');
    if (mb_strlen($new) < ($u['role'] === 'admin' ? 8 : 6)) fail('নতুন পাসওয়ার্ড আরও লম্বা দিন।');
    hmutate('users', function (&$us) use ($u, $new) { foreach ($us as &$x) if ($x['id'] === $u['id']) $x['hash'] = password_hash($new, PASSWORD_DEFAULT); });
    drop_devices_of($u['id']);
    audit($u, 'নিজের পাসওয়ার্ড বদল');
    out(['ok' => true]);
}

/* ----- স্কুল ও কলেজ ----- */
case 'school_load': {
    $u = auth(); school_guard($u);
    out(school_data($u));
}
case 'school_cost_add': {
    $u = auth(); school_guard($u);
    $date = str_in($IN, 'date', 10);
    if (!valid_date($date)) fail('তারিখ ঠিক নেই।');
    if ($u['role'] !== 'admin' && ($date > date('Y-m-d') || $date < date('Y-m-d', strtotime('-7 days')))) fail('আজ থেকে ৭ দিনের পুরনো বা ভবিষ্যতের তারিখে এন্ট্রি দিতে অ্যাডমিন লাগবে।');
    $cat = str_in($IN, 'category', 80);
    if (!in_array($cat, SCHOOL_CATS, true)) fail('খাত বেছে নিন।');
    $rec = school_ledger_add(['id' => new_id(), 'date' => $date, 'kind' => 'daily', 'category' => SCHOOL_PREFIX . $cat, 'amount' => amount_in($IN),
        'name' => str_in($IN, 'name', 100), 'mobile' => '', 'address' => '', 'project' => '', 'ref' => str_in($IN, 'ref', 40), 'mode' => str_in($IN, 'mode', 30),
        'note' => str_in($IN, 'note', 300), 'personId' => '', 'month' => '', 'school' => 'cost',
        'by' => $u['id'], 'createdAt' => date('Y-m-d H:i:s'), 'sms' => ['status' => 'pending']]);
    audit($u, 'এন্ট্রি যোগ', ['id' => $rec['id'], 'amount' => $rec['amount'], 'kind' => 'daily', 'school' => 'cost']);
    out(['ok' => true, 'entry' => $rec]);
}
case 'school_salary_pay': {
    $u = auth(true);
    $sid = str_in($IN, 'staffId', 20); $month = str_in($IN, 'month', 7); $date = str_in($IN, 'date', 10);
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) fail('মাস ঠিক নেই।');
    if (!valid_date($date)) fail('তারিখ ঠিক নেই।');
    $amount = amount_in($IN);
    $rec = hmutate('school-staff', function (&$st) use ($sid, $month, $date, $amount, $u, $IN) {
        foreach ($st as &$x) if ($x['id'] === $sid && empty($x['deleted'])) {
            if (!empty($x['paid'][$month])) fail('এই মাসের বেতন আগেই দেওয়া হয়েছে।');
            $saved = school_ledger_add(['id' => new_id(), 'date' => $date, 'kind' => 'daily', 'category' => SCHOOL_SALARY_CAT, 'amount' => $amount,
                'name' => $x['name'] . ($x['post'] !== '' ? ' (' . $x['post'] . ')' : ''), 'mobile' => '', 'address' => '', 'project' => '',
                'ref' => str_in($IN, 'ref', 40), 'mode' => str_in($IN, 'mode', 30), 'note' => str_in($IN, 'note', 300),
                'personId' => '', 'month' => $month, 'school' => 'salary', 'staffId' => $sid,
                'by' => $u['id'], 'createdAt' => date('Y-m-d H:i:s'), 'sms' => ['status' => 'pending']]);
            $x['paid'][$month] = ['amount' => $saved['amount'], 'date' => $saved['date'], 'entry' => $saved['id'], 'by' => $u['id']];
            return $saved;
        }
        fail('তালিকায় এই নাম পাওয়া যায়নি।', 404);
    });
    audit($u, 'স্কুল: বেতন পরিশোধ', ['id' => $rec['id'], 'name' => $rec['name'], 'month' => $month, 'amount' => $amount]);
    out(['ok' => true, 'entry' => $rec] + school_data($u));
}
/* ----- অনুষ্ঠান বহি: bookings of the year's pujas and ceremonies held at the ashram -----
   Everyone except the pranami collectors can see the book and add a booking (so a date can be checked);
   changing or removing one is for the admin, and every change is in the audit log. */
case 'booking_list': {
    $u = auth(); school_guard($u);
    out(['ok' => true, 'bookings' => bookings_live()]);
}
case 'booking_save': {
    $u = auth(); school_guard($u);
    $id = str_in($IN, 'id', 20);
    if ($id !== '' && $u['role'] !== 'admin') fail('বুকিং বদলাতে অ্যাডমিন লাগবে।', 403);
    $ev = str_in($IN, 'eventDate', 10); $bk = str_in($IN, 'bookingDate', 10);
    if (!valid_date($ev)) fail('অনুষ্ঠানের তারিখ দিন।');
    if ($bk === '') $bk = date('Y-m-d'); elseif (!valid_date($bk)) fail('বুকিং তারিখ ঠিক নেই।');
    $name = str_in($IN, 'name', 100); if ($name === '') fail('আয়োজন কর্তার নাম লিখুন।');
    /* up to three numbers; the first is the one SMS receipts go to */
    $mobs = [];
    foreach (['mobile', 'mobile2', 'mobile3'] as $i => $k) {
        $raw = str_in($IN, $k, 20); if ($raw === '') continue;
        $m = norm_mobile($raw);
        if ($m === '') fail(bn_digits((string)($i + 1)) . ' নম্বর মোবাইল ঠিক নেই। ১১ অঙ্কের নম্বর দিন (01XXXXXXXXX)।');
        if (!in_array($m, $mobs, true)) $mobs[] = $m;
    }
    $mobile = $mobs[0] ?? '';
    $people = (int)strtr(str_in($IN, 'people', 8), ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9']);
    $f = ['bookingDate' => $bk, 'eventDate' => $ev, 'name' => $name, 'address' => str_in($IN, 'address', 200), 'mobile' => $mobile, 'mobile2' => $mobs[1] ?? '', 'mobile3' => $mobs[2] ?? '',
        'kusti' => str_in($IN, 'kusti', 100), 'gotra' => str_in($IN, 'gotra', 60), 'occasion' => str_in($IN, 'occasion', 120),
        'amount' => amount_in($IN, 'amount', false), 'people' => max(0, $people), 'items' => str_in($IN, 'items', 600), 'settled' => !empty($IN['settled'])];
    [$pay, $payDate, $mode] = booking_pay_input($IN, $u);
    $entry = null;
    $rec = hmutate('bookings', function (&$all) use ($id, $f, $u, $pay, $payDate, $mode, &$entry) {
        if ($id === '') {
            $y = substr($f['eventDate'], 0, 4); $max = 0;
            foreach ($all as $b) if (substr($b['eventDate'], 0, 4) === $y) $max = max($max, (int)($b['serial'] ?? 0));
            $all[] = ['id' => new_id(), 'serial' => $max + 1] + $f + ['payments' => [], 'by' => $u['id'], 'createdAt' => date('Y-m-d H:i:s')];
            $k = array_key_last($all);
        } else {
            $k = null;
            foreach ($all as $i => $b) if ($b['id'] === $id && empty($b['deleted'])) $k = $i;
            if ($k === null) fail('বুকিং পাওয়া যায়নি।', 404);
            $old = array_intersect_key($all[$k], $f);
            $all[$k] = array_merge($all[$k], $f); $all[$k]['history'][] = ['at' => date('Y-m-d H:i:s'), 'by' => $u['id'], 'old' => $old];
        }
        if ($pay > 0) $entry = booking_payment($all[$k], $pay, $payDate, $mode, $u);
        return $all[$k];
    });
    audit($u, $id === '' ? 'অনুষ্ঠান বুকিং' : 'অনুষ্ঠান বুকিং সম্পাদনা', ['name' => $rec['name'] . ', ' . $rec['eventDate'], 'amount' => $rec['amount']] + ($pay > 0 ? ['paid' => $pay] : []));
    booking_after_pay($u, $entry);
    out(['ok' => true, 'booking' => $rec, 'bookings' => bookings_live()]);
}
case 'booking_pay': {
    $u = auth(); school_guard($u);
    $id = str_in($IN, 'id', 20);
    [$pay, $payDate, $mode] = booking_pay_input($IN, $u);
    $settle = !empty($IN['settled']);
    if ($pay <= 0 && !$settle) fail('জমার টাকার পরিমাণ লিখুন।');
    $entry = null;
    $rec = hmutate('bookings', function (&$all) use ($id, $u, $pay, $payDate, $mode, $settle, &$entry) {
        foreach ($all as &$b) if ($b['id'] === $id && empty($b['deleted'])) {
            if ($pay > 0) $entry = booking_payment($b, $pay, $payDate, $mode, $u);
            if ($settle) $b['settled'] = true;
            return $b;
        }
        fail('বুকিং পাওয়া যায়নি।', 404);
    });
    audit($u, 'অনুষ্ঠান বুকিং: টাকা জমা', ['name' => $rec['name'] . ', ' . $rec['eventDate'], 'amount' => $pay] + ($settle ? ['settled' => 'পুরো পরিশোধিত'] : []));
    booking_after_pay($u, $entry);
    out(['ok' => true, 'booking' => $rec, 'bookings' => bookings_live()]);
}
case 'booking_delete': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20); $reason = str_in($IN, 'reason', 200);
    if ($reason === '') fail('বাতিলের কারণ লিখুন।');
    $rec = hmutate('bookings', function (&$all) use ($id, $u, $reason) {
        foreach ($all as &$b) if ($b['id'] === $id && empty($b['deleted'])) { $b['deleted'] = true; $b['deletedAt'] = date('Y-m-d H:i:s'); $b['deletedBy'] = $u['id']; $b['deleteReason'] = $reason; return $b; }
        fail('বুকিং পাওয়া যায়নি।', 404);
    });
    audit($u, 'অনুষ্ঠান বুকিং বাতিল', ['name' => $rec['name'] . ', ' . $rec['eventDate'], 'reason' => $reason]);
    out(['ok' => true, 'bookings' => bookings_live()]);
}

case 'school_staff_save': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20); $name = str_in($IN, 'name', 100); $type = str_in($IN, 'type', 10);
    if ($name === '') fail('নাম লিখুন।');
    if (!isset(STAFF_TYPES[$type])) fail('শিক্ষক না স্টাফ, বেছে নিন।');
    $mobRaw = str_in($IN, 'mobile', 20); $mobile = norm_mobile($mobRaw);
    if ($mobRaw !== '' && $mobile === '') fail('মোবাইল নম্বর ঠিক নেই। ১১ অঙ্কের নম্বর দিন (01XXXXXXXXX)।');
    $join = str_in($IN, 'joinDate', 10);
    if ($join !== '' && !valid_date($join)) fail('যোগদানের তারিখ ঠিক নেই।');
    $f = ['name' => $name, 'post' => str_in($IN, 'post', 80), 'type' => $type, 'subject' => str_in($IN, 'subject', 80), 'mobile' => $mobile,
        'address' => str_in($IN, 'address', 200), 'joinDate' => $join, 'salary' => amount_in($IN, 'salary', false), 'note' => str_in($IN, 'note', 300),
        'active' => !isset($IN['active']) || !empty($IN['active'])];
    hmutate('school-staff', function (&$st) use ($id, $f, $u) {
        if ($id === '') { $st[] = ['id' => new_id()] + $f + ['paid' => [], 'by' => $u['id'], 'createdAt' => date('Y-m-d H:i:s')]; return; }
        foreach ($st as &$x) if ($x['id'] === $id && empty($x['deleted'])) { $x = array_merge($x, $f); return; }
        fail('তালিকায় এই নাম পাওয়া যায়নি।', 404);
    });
    audit($u, $id === '' ? 'স্কুল: শিক্ষক/স্টাফ যোগ' : 'স্কুল: শিক্ষক/স্টাফের তথ্য বদল', ['name' => $name, 'post' => $f['post'], 'salary' => $f['salary']]);
    out(school_data($u));
}
case 'school_staff_delete': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20);
    $name = hmutate('school-staff', function (&$st) use ($id, $u) {
        foreach ($st as &$x) if ($x['id'] === $id && empty($x['deleted'])) { $x['deleted'] = true; $x['deletedAt'] = date('Y-m-d H:i:s'); $x['deletedBy'] = $u['id']; return $x['name']; }
        fail('তালিকায় এই নাম পাওয়া যায়নি।', 404);
    });
    audit($u, 'স্কুল: শিক্ষক/স্টাফ তালিকা থেকে বাদ', ['name' => $name]);
    out(school_data($u));
}

case 'restore': {
    $u = auth(true);
    $b = $IN['backup'] ?? null;
    if (!is_array($b) || ($b['app'] ?? '') !== 'basudev-hisab' || !isset($b['ledger'], $b['people']) || !is_array($b['ledger']) || !is_array($b['people']))
        fail('এটা বাসুদেব যোগাশ্রম হিসাবের ব্যাকআপ ফাইল নয়।');
    foreach (array_keys($b['ledger']) as $k) if (!preg_match('/^ledger-\d{4}$/', (string)$k)) fail('ব্যাকআপ ফাইলটি নষ্ট।');
    if (str_in($IN, 'confirm', 20) !== 'yes') fail('নিশ্চিত করার ঘরে টিক দিন।');
    /* first keep a copy of the current data, so a wrong restore can be undone */
    $snap = hdir() . '/backups/before-restore-' . date('Ymd-His');
    @mkdir($snap, 0750, true);
    foreach (glob(hdir() . '/*.json') ?: [] as $f) @copy($f, $snap . '/' . basename($f));
    foreach (glob(hdir() . '/ledger-*.json') ?: [] as $f) if (!isset($b['ledger'][basename($f, '.json')])) @unlink($f);
    foreach ($b['ledger'] as $k => $rows) hwrite($k, array_values(is_array($rows) ? $rows : []));
    hwrite('people', array_values($b['people']));
    if (!empty($b['areas']) && is_array($b['areas'])) hwrite('areas', array_values(array_filter($b['areas'], fn($x) => $x !== 'অন্যান্য')));
    if (!empty($b['cats']) && is_array($b['cats'])) hwrite('categories', $b['cats']);
    if (!empty($b['sms']) && is_array($b['sms'])) hwrite('sms', $b['sms']);
    if (!empty($b['events']) && is_array($b['events'])) hwrite('events', $b['events']);
    if (isset($b['schoolStaff']) && is_array($b['schoolStaff'])) hwrite('school-staff', array_values($b['schoolStaff']));
    if (isset($b['bookings']) && is_array($b['bookings'])) hwrite('bookings', array_values($b['bookings']));
    $n = array_sum(array_map(fn($r) => is_array($r) ? count($r) : 0, $b['ledger']));
    audit($u, 'ব্যাকআপ থেকে পুনরুদ্ধার', ['name' => ($b['created'] ?? '') . ' এর ব্যাকআপ, ' . $n . 'টি এন্ট্রি', 'saved' => basename($snap)]);
    out(['ok' => true, 'entries' => $n, 'people' => count($b['people'])]);
}

/* ----- invitation SMS for the ashram's yearly events ----- */
case 'events': {
    auth(true);
    $camps = array_map(function ($c) {
        $n = ['sent' => 0, 'failed' => 0, 'pending' => 0];
        foreach ($c['to'] as $r) $n[$r['s']]++;
        unset($c['to']); return $c + $n;
    }, hread('invites'));
    out(['ok' => true, 'events' => hread('events'), 'campaigns' => array_reverse(array_slice($camps, -30))]);
}
case 'event_save': {
    $u = auth(true);
    $ev = ['id' => str_in($IN, 'id', 20) ?: new_id(), 'name' => str_in($IN, 'name', 80), 'when' => str_in($IN, 'when', 60), 'template' => str_in($IN, 'template', 600)];
    if ($ev['name'] === '') fail('অনুষ্ঠানের নাম লিখুন।');
    if ($ev['template'] === '') fail('আমন্ত্রণের বার্তা লিখুন।');
    hmutate('events', function (&$e) use ($ev) { foreach ($e as &$x) if ($x['id'] === $ev['id']) { $x = $ev; return; } $e[] = $ev; });
    audit($u, 'অনুষ্ঠান সংরক্ষণ', ['name' => $ev['name']]);
    out(['ok' => true, 'events' => hread('events')]);
}
case 'event_delete': {
    $u = auth(true);
    $id = str_in($IN, 'id', 20);
    hmutate('events', function (&$e) use ($id) { $e = array_values(array_filter($e, fn($x) => $x['id'] !== $id)); });
    audit($u, 'অনুষ্ঠান মুছে ফেলা', ['id' => $id]);
    out(['ok' => true, 'events' => hread('events')]);
}
case 'invite_start': {
    $u = auth(true);
    if (!sms_cfg()['enabled']) fail('SMS এখনো চালু হয়নি। আগে SMS সেটিংসে Robi-র তথ্য দিয়ে চালু করুন।');
    $groups = array_values(array_intersect((array)($IN['groups'] ?? []), array_keys(LISTS)));
    if (!$groups) fail('কাদের পাঠাবেন, অন্তত একটি তালিকা বেছে নিন।');
    $text = str_in($IN, 'text', 600); $name = str_in($IN, 'name', 80); $when = str_in($IN, 'when', 60);
    if ($text === '') fail('বার্তা খালি রাখা যাবে না।');
    /* one message per mobile number, even if the person is in two lists */
    $to = [];
    foreach (hread('people') as $p) {
        if (!empty($p['deleted']) || !in_array($p['list'], $groups, true) || !$p['mobile'] || isset($to[$p['mobile']])) continue;
        $to[$p['mobile']] = ['m' => $p['mobile'], 'n' => $p['name'], 's' => 'pending', 'i' => ''];
    }
    if (!$to) fail('বেছে নেওয়া তালিকায় মোবাইল নম্বরসহ কেউ নেই।');
    $camp = ['id' => new_id(), 'event' => $name, 'when' => $when, 'text' => $text, 'groups' => $groups, 'at' => date('Y-m-d H:i'), 'by' => $u['id'], 'to' => array_values($to)];
    hmutate('invites', function (&$c) use ($camp) { $c[] = $camp; });
    audit($u, 'আমন্ত্রণ SMS শুরু', ['name' => $name, 'count' => count($to)]);
    out(['ok' => true, 'id' => $camp['id'], 'total' => count($to)]);
}
case 'invite_send': {
    /* sends the next batch; the app calls this again until nothing is pending */
    $u = auth(true);
    $id = str_in($IN, 'id', 20); $retry = !empty($IN['retry']);
    $c = sms_cfg();
    $camp = null;
    foreach (hread('invites') as $x) if ($x['id'] === $id) $camp = $x;
    if (!$camp) fail('এই আমন্ত্রণ পাওয়া যায়নি।', 404);
    if ($retry) {
        hmutate('invites', function (&$all) use ($id) { foreach ($all as &$x) if ($x['id'] === $id) foreach ($x['to'] as &$r) if ($r['s'] === 'failed') $r['s'] = 'pending'; });
        foreach (hread('invites') as $x) if ($x['id'] === $id) $camp = $x;
    }
    $want = 'pending';
    $batch = [];
    foreach ($camp['to'] as $k => $r) { if ($r['s'] === $want) $batch[$k] = $r; if (count($batch) >= 20) break; }
    $res = [];
    if ($batch) {
        $jobs = [];
        foreach ($batch as $k => $r) $jobs[$k] = [$r['m'], strtr($camp['text'], ['{নাম}' => $r['n'] ?: 'ভক্ত', '{অনুষ্ঠান}' => $camp['event'], '{তারিখ}' => $camp['when']])];
        $res = sms_send_many($jobs, $c);
        hmutate('invites', function (&$all) use ($id, $res) {
            foreach ($all as &$x) if ($x['id'] === $id) foreach ($res as $k => [$ok, $info]) { $x['to'][$k]['s'] = $ok ? 'sent' : 'failed'; $x['to'][$k]['i'] = $info; }
        });
    }
    $n = ['sent' => 0, 'failed' => 0, 'pending' => 0];
    foreach (hread('invites') as $x) if ($x['id'] === $id) foreach ($x['to'] as $r) $n[$r['s']]++;
    if (!$batch || !$n['pending']) audit($u, 'আমন্ত্রণ SMS পাঠানো', ['name' => $camp['event'], 'sent' => $n['sent'], 'failed' => $n['failed']]);
    out(['ok' => true, 'done' => $n['pending'] === 0] + $n);
}
case 'invite_detail': {
    auth(true);
    $id = str_in($IN, 'id', 20);
    foreach (hread('invites') as $x) if ($x['id'] === $id) out(['ok' => true, 'campaign' => $x]);
    fail('পাওয়া যায়নি।', 404);
}

case 'ping': { auth(); out(['ok' => true]); }

case 'audit': {
    auth(true);
    $f = hdir() . '/audit.log';
    $lines = file_exists($f) ? array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: [], -400) : [];
    out(['ok' => true, 'log' => array_reverse(array_map(fn($l) => json_decode($l, true), $lines))]);
}

/* ----- CSV download (one-time link, works with Android DownloadManager) ----- */
case 'export_link': {
    $u = auth(true);
    if (str_in($IN, 'what', 10) === 'backup') audit($u, 'পূর্ণ ব্যাকআপ ডাউনলোড');
    $code = bin2hex(random_bytes(16));
    hmutate('dl', function (&$d) use ($code, $IN) {
        foreach ($d as $k => $v) if ($v['exp'] < time()) unset($d[$k]);
        $d[$code] = ['exp' => time() + 120, 'what' => str_in($IN, 'what', 10), 'from' => str_in($IN, 'from', 10), 'to' => str_in($IN, 'to', 10)];
    });
    out(['ok' => true, 'url' => 'api.php?a=export&c=' . $code]);
}
case 'export': {
    $code = (string)($_GET['c'] ?? '');
    $job = hmutate('dl', function (&$d) use ($code) { $j = $d[$code] ?? null; unset($d[$code]); return $j; });
    if (!$job || $job['exp'] < time()) { header('Content-Type: text/plain; charset=utf-8'); http_response_code(410); exit('লিংকের মেয়াদ শেষ। অ্যাপ থেকে আবার ডাউনলোড চাপুন।'); }
    if ($job['what'] === 'backup') {
        /* everything needed to rebuild the ledger; password hashes and login sessions are left out */
        $b = ['app' => 'basudev-hisab', 'version' => 1, 'created' => date('Y-m-d H:i:s'),
              'users' => array_map('public_user', hread('users')), 'areas' => areas_list(), 'cats' => cats_list(), 'events' => hread('events'), 'people' => hread('people'), 'schoolStaff' => hread('school-staff'), 'bookings' => hread('bookings'), 'sms' => sms_cfg(), 'ledger' => []];
        foreach (glob(hdir() . '/ledger-*.json') ?: [] as $f) $b['ledger'][basename($f, '.json')] = hread(basename($f, '.json'));
        $f = hdir() . '/audit.log';
        $b['audit'] = file_exists($f) ? array_map(fn($l) => json_decode($l, true), file($f, FILE_IGNORE_NEW_LINES) ?: []) : [];
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="basudev-hisab-backup_' . date('Y-m-d_Hi') . '.json"');
        echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
    $rows = [];
    if ($job['what'] === 'people') {
        $rows[] = ['তালিকা', 'এলাকা', 'নাম', 'ঠিকানা', 'মোবাইল', 'টাকা', 'জমির পরিমাণ', 'বিবরণ', 'তারিখ', 'সদস্য নং', 'মন্তব্য'];
        foreach (hread('people') as $p) if (empty($p['deleted'])) $rows[] = [LISTS[$p['list']] ?? '', $p['area'], $p['name'], $p['address'], $p['mobile'], $p['amount'], $p['land'], $p['details'], $p['date'], $p['memberNo'], $p['note']];
        $fname = 'ashram-talika.csv';
    } else {
        $from = valid_date($job['from']) ? $job['from'] : '2000-01-01'; $to = valid_date($job['to']) ? $job['to'] : '2100-12-31';
        $rows[] = ['তারিখ', 'ক্রমিক', 'ধরন', 'খাত', 'প্রকল্প', 'নাম', 'মোবাইল', 'ঠিকানা', 'রসিদ', 'মাধ্যম', 'টাকা', 'মন্তব্য', 'SMS'];
        $all = [];
        for ($y = (int)substr($from, 0, 4); $y <= min((int)substr($to, 0, 4), (int)date('Y') + 1); $y++) $all = array_merge($all, hread("ledger-$y"));
        usort($all, fn($a, $b) => [$a['date'], $a['kind'], $a['serial']] <=> [$b['date'], $b['kind'], $b['serial']]);
        foreach ($all as $r) if (empty($r['deleted']) && $r['date'] >= $from && $r['date'] <= $to)
            $rows[] = [$r['date'], $r['serial'], KINDS[$r['kind']], $r['category'], $r['project'], $r['name'], $r['mobile'], $r['address'], $r['ref'], $r['mode'], $r['amount'], $r['note'], $r['sms']['status'] ?? ''];
        $fname = "ashram-hisab_{$from}_{$to}.csv";
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    foreach ($rows as $r) fputcsv($o, $r);
    exit;
}

default:
    fail('অজানা অনুরোধ।', 404);
}
