<?php
// Tayfun Chat - PWA sohbet uygulamasi (tek dosya PHP, InfinityFree uyumlu)
header('X-Content-Type-Options: nosniff');
$DATA_FILE = __DIR__ . '/chat-data.php';

function load_data($file) {
    $empty = ['users'=>[], 'sessions'=>[], 'convs'=>[], 'messages'=>[], 'seq'=>0];
    if (!file_exists($file)) return $empty;
    $raw = @file_get_contents($file);
    if ($raw === false) return $empty;
    $pos = strpos($raw, "\n");
    if ($pos === false) return $empty;
    $d = json_decode(substr($raw, $pos + 1), true);
    if (!is_array($d)) return $empty;
    return array_merge($empty, $d);
}
function save_data($file, $data) {
    // Ilk satir PHP exit: dosyaya dogrudan erisilirse veri gorunmez (bos/404 gibi)
    $content = "<?php http_response_code(404); exit; ?>\n" . json_encode($data, JSON_UNESCAPED_UNICODE);
    $fp = @fopen($file, 'c+');
    if (!$fp) { @file_put_contents($file, $content, LOCK_EX); return; }
    flock($fp, LOCK_EX);
    ftruncate($fp, 0); rewind($fp); fwrite($fp, $content); fflush($fp);
    flock($fp, LOCK_UN); fclose($fp);
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
}
function out($arr, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}
function pub_user($u, $data) {
    $rec = $data['users'][$u] ?? null;
    if (!$rec) return ['username'=>$u, 'display'=>$u, 'status'=>'', 'online'=>false];
    return ['username'=>$u, 'display'=>$rec['display'], 'status'=>$rec['status'] ?? '',
            'online'=>(time() - ($rec['last_seen'] ?? 0)) < 35];
}
function current_user($data) {
    $tok = $_COOKIE['tc_session'] ?? '';
    if (!$tok) return null;
    $h = hash('sha256', $tok);
    $s = $data['sessions'][$h] ?? null;
    if (!$s || ($s['exp'] ?? 0) < time()) return null;
    return $s['user'];
}
function make_session(&$data, $user) {
    $tok = bin2hex(random_bytes(32));
    $data['sessions'][hash('sha256', $tok)] = ['user'=>$user, 'exp'=>time() + 86400 * 30];
    // eski oturumlari temizle
    foreach ($data['sessions'] as $k => $s) if (($s['exp'] ?? 0) < time()) unset($data['sessions'][$k]);
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie('tc_session', $tok, ['expires'=>time() + 86400 * 30, 'path'=>'/',
        'httponly'=>true, 'samesite'=>'Lax', 'secure'=>$secure]);
}
function conv_view($id, $c, $me, $data) {
    $others = array_values(array_diff($c['members'], [$me]));
    $title = $c['name'] ?? '';
    $online = false;
    if ($c['type'] === 'dm') {
        $o = $others[0] ?? $me;
        $pu = pub_user($o, $data);
        $title = $pu['display']; $online = $pu['online'];
    }
    $last = null; $unread = 0;
    foreach ($data['messages'] as $m) {
        if ($m['conv'] !== $id) continue;
        $last = $m;
        if ($m['from'] !== $me && !in_array($me, $m['read_by'], true)) $unread++;
    }
    $typing = [];
    foreach ($others as $o) {
        $t = $data['users'][$o]['typing'][$id] ?? 0;
        if (time() - $t < 4) $typing[] = $o;
    }
    return ['id'=>$id, 'type'=>$c['type'], 'title'=>$title, 'members'=>$c['members'],
        'others'=>$others, 'online'=>$online, 'unread'=>$unread, 'typing'=>$typing,
        'last'=>$last ? ['text'=>$last['text'], 'ts'=>$last['ts'], 'from'=>$last['from']] : null,
        'created'=>$c['created']];
}

if (isset($_GET['api'])) {
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') out(['error'=>'Gecersiz istek'], 400);
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) $in = [];
    $action = $_GET['api'];
    $data = load_data($DATA_FILE);
    $me = current_user($data);

    if ($action === 'register') {
        $u = strtolower(trim($in['username'] ?? ''));
        $p = $in['password'] ?? '';
        $display = trim($in['display'] ?? '');
        if (!preg_match('/^[a-z0-9_]{3,20}$/', $u)) out(['error'=>'Kullanici adi 3-20 karakter, kucuk harf/rakam/_ olmali'], 400);
        if (strlen($p) < 4) out(['error'=>'Sifre en az 4 karakter olmali'], 400);
        if (isset($data['users'][$u])) out(['error'=>'Bu kullanici adi alinmis'], 409);
        $data['users'][$u] = ['display'=>$display !== '' ? mb_substr($display, 0, 40) : $u,
            'status'=>'', 'pass'=>password_hash($p, PASSWORD_DEFAULT),
            'created'=>time(), 'last_seen'=>time(), 'typing'=>[], 'last_send'=>0];
        make_session($data, $u);
        save_data($DATA_FILE, $data);
        out(['ok'=>true, 'me'=>pub_user($u, $data)]);
    }
    if ($action === 'login') {
        $u = strtolower(trim($in['username'] ?? ''));
        $p = $in['password'] ?? '';
        $rec = $data['users'][$u] ?? null;
        if (!$rec || !password_verify($p, $rec['pass'])) out(['error'=>'Kullanici adi veya sifre yanlis'], 401);
        $data['users'][$u]['last_seen'] = time();
        make_session($data, $u);
        save_data($DATA_FILE, $data);
        out(['ok'=>true, 'me'=>pub_user($u, $data)]);
    }
    if (!$me || !isset($data['users'][$me])) out(['error'=>'Giris gerekli'], 401);
    $data['users'][$me]['last_seen'] = time(); // heartbeat

    if ($action === 'logout') {
        $tok = $_COOKIE['tc_session'] ?? '';
        unset($data['sessions'][hash('sha256', $tok)]);
        setcookie('tc_session', '', ['expires'=>time() - 3600, 'path'=>'/', 'httponly'=>true, 'samesite'=>'Lax']);
        save_data($DATA_FILE, $data);
        out(['ok'=>true]);
    }
    if ($action === 'me') { save_data($DATA_FILE, $data); out(['me'=>pub_user($me, $data)]); }
    if ($action === 'profile') {
        $display = trim($in['display'] ?? '');
        if ($display !== '') $data['users'][$me]['display'] = mb_substr($display, 0, 40);
        $data['users'][$me]['status'] = mb_substr(trim($in['status'] ?? ''), 0, 80);
        save_data($DATA_FILE, $data);
        out(['ok'=>true, 'me'=>pub_user($me, $data)]);
    }
    if ($action === 'search') {
        $q = strtolower(trim($in['q'] ?? ''));
        $res = [];
        foreach ($data['users'] as $u => $rec) {
            if ($u === $me) continue;
            if ($q === '' || strpos($u, $q) !== false || strpos(mb_strtolower($rec['display']), $q) !== false)
                $res[] = pub_user($u, $data);
            if (count($res) >= 30) break;
        }
        save_data($DATA_FILE, $data);
        out(['users'=>$res]);
    }
    if ($action === 'start_dm') {
        $o = strtolower(trim($in['user'] ?? ''));
        if ($o === $me || !isset($data['users'][$o])) out(['error'=>'Kullanici bulunamadi'], 404);
        foreach ($data['convs'] as $id => $c) {
            if ($c['type'] === 'dm' && count($c['members']) === 2 &&
                in_array($me, $c['members'], true) && in_array($o, $c['members'], true)) {
                save_data($DATA_FILE, $data);
                out(['conv'=>conv_view($id, $c, $me, $data)]);
            }
        }
        $id = 'c' . (++$data['seq']) . bin2hex(random_bytes(3));
        $data['convs'][$id] = ['type'=>'dm', 'members'=>[$me, $o], 'name'=>'', 'created'=>time()];
        save_data($DATA_FILE, $data);
        out(['conv'=>conv_view($id, $data['convs'][$id], $me, $data)]);
    }
    if ($action === 'create_group') {
        $name = mb_substr(trim($in['name'] ?? ''), 0, 50);
        $members = [$me];
        foreach (($in['members'] ?? []) as $m) {
            $m = strtolower(trim($m));
            if ($m !== $me && isset($data['users'][$m]) && !in_array($m, $members, true)) $members[] = $m;
        }
        if ($name === '') out(['error'=>'Grup adi gerekli'], 400);
        if (count($members) < 2) out(['error'=>'En az bir uye sec'], 400);
        $id = 'c' . (++$data['seq']) . bin2hex(random_bytes(3));
        $data['convs'][$id] = ['type'=>'group', 'members'=>$members, 'name'=>$name, 'created'=>time()];
        save_data($DATA_FILE, $data);
        out(['conv'=>conv_view($id, $data['convs'][$id], $me, $data)]);
    }
    if ($action === 'add_member') {
        $id = $in['conv'] ?? ''; $o = strtolower(trim($in['user'] ?? ''));
        $c = $data['convs'][$id] ?? null;
        if (!$c || $c['type'] !== 'group' || !in_array($me, $c['members'], true)) out(['error'=>'Grup bulunamadi'], 404);
        if (!isset($data['users'][$o])) out(['error'=>'Kullanici bulunamadi'], 404);
        if (!in_array($o, $c['members'], true)) $data['convs'][$id]['members'][] = $o;
        save_data($DATA_FILE, $data);
        out(['conv'=>conv_view($id, $data['convs'][$id], $me, $data)]);
    }
    if ($action === 'list') {
        $list = [];
        foreach ($data['convs'] as $id => $c)
            if (in_array($me, $c['members'], true)) $list[] = conv_view($id, $c, $me, $data);
        usort($list, function($a, $b) {
            $ta = $a['last']['ts'] ?? $a['created']; $tb = $b['last']['ts'] ?? $b['created'];
            return $tb <=> $ta;
        });
        save_data($DATA_FILE, $data);
        out(['convs'=>$list, 'me'=>pub_user($me, $data)]);
    }
    if ($action === 'messages') {
        $id = $in['conv'] ?? ''; $after = (int)($in['after'] ?? 0);
        $c = $data['convs'][$id] ?? null;
        if (!$c || !in_array($me, $c['members'], true)) out(['error'=>'Sohbet bulunamadi'], 404);
        $msgs = []; $changed = false;
        foreach ($data['messages'] as $i => $m) {
            if ($m['conv'] !== $id) continue;
            if ($m['from'] !== $me && !in_array($me, $m['read_by'], true)) {
                $data['messages'][$i]['read_by'][] = $me; $m['read_by'][] = $me; $changed = true;
            }
            if ($m['id'] > $after) $msgs[] = $m;
        }
        // okundu bilgisi guncellensin diye son mesajlarin read_by durumu da doner
        $reads = [];
        foreach ($data['messages'] as $m) if ($m['conv'] === $id) $reads[$m['id']] = $m['read_by'];
        save_data($DATA_FILE, $data);
        out(['messages'=>$msgs, 'reads'=>$reads, 'conv'=>conv_view($id, $c, $me, $data)]);
    }
    if ($action === 'send') {
        $id = $in['conv'] ?? '';
        $text = trim($in['text'] ?? '');
        $c = $data['convs'][$id] ?? null;
        if (!$c || !in_array($me, $c['members'], true)) out(['error'=>'Sohbet bulunamadi'], 404);
        if ($text === '') out(['error'=>'Mesaj bos olamaz'], 400);
        $text = mb_substr($text, 0, 1000);
        $now = microtime(true);
        if ($now - ($data['users'][$me]['last_send'] ?? 0) < 0.7) out(['error'=>'Cok hizli gonderiyorsun'], 429);
        $data['users'][$me]['last_send'] = $now;
        unset($data['users'][$me]['typing'][$id]);
        $msg = ['id'=>++$data['seq'], 'conv'=>$id, 'from'=>$me, 'text'=>$text,
                'ts'=>time(), 'read_by'=>[$me]];
        $data['messages'][] = $msg;
        if (count($data['messages']) > 20000) $data['messages'] = array_slice($data['messages'], -20000);
        save_data($DATA_FILE, $data);
        out(['message'=>$msg]);
    }
    if ($action === 'typing') {
        $id = $in['conv'] ?? '';
        if (isset($data['convs'][$id])) $data['users'][$me]['typing'][$id] = time();
        save_data($DATA_FILE, $data);
        out(['ok'=>true]);
    }
    out(['error'=>'Bilinmeyen istek'], 400);
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Tayfun Chat</title>
<meta name="theme-color" content="#0a0a0e">
<link rel="manifest" href="manifest.json" crossorigin="use-credentials">
<link rel="icon" href="icons/icon-192.png">
<link rel="apple-touch-icon" href="icons/icon-180.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Tayfun Chat">
<style>
*{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent}
:root{--bg:#0a0a0e;--panel:#14141c;--panel2:#1c1c26;--red:#e50914;--text:#fff;--muted:#9a9aad;--line:#262633}
html,body{height:100%}
body{font-family:-apple-system,"Segoe UI",Roboto,Arial,sans-serif;background:var(--bg);color:var(--text);overflow:hidden}
button{font-family:inherit;cursor:pointer;border:0;background:none;color:inherit}
input,textarea{font-family:inherit;color:var(--text)}
.hidden{display:none!important}
/* Giris */
#auth{height:100%;display:flex;align-items:center;justify-content:center;padding:20px;background:radial-gradient(600px 400px at 50% -10%,rgba(229,9,20,.25),transparent),var(--bg)}
.authbox{width:100%;max-width:380px;background:var(--panel);border:1px solid var(--line);border-radius:20px;padding:28px 24px;text-align:center}
.authbox img{width:84px;height:84px;border-radius:20px}
.authbox h1{font-size:28px;margin:12px 0 4px}.authbox h1 span{color:var(--red)}
.authbox p{color:var(--muted);font-size:14px;margin-bottom:20px}
.authbox input{width:100%;background:var(--panel2);border:1px solid var(--line);border-radius:12px;padding:14px;margin-bottom:10px;font-size:16px;outline:none}
.authbox input:focus{border-color:var(--red)}
.bigbtn{width:100%;background:var(--red);color:#fff;font-size:16px;font-weight:700;padding:14px;border-radius:12px;margin-top:4px}
.bigbtn:active{opacity:.85}
.switch{color:var(--muted);font-size:14px;margin-top:16px}.switch b{color:var(--red);cursor:pointer}
.err{color:#ff5b63;font-size:14px;min-height:20px;margin-top:8px}
/* Uygulama */
#app{height:100%;display:flex;flex-direction:column;max-width:760px;margin:0 auto;background:var(--bg)}
header{display:flex;align-items:center;gap:10px;padding:calc(12px + env(safe-area-inset-top)) 16px 12px;border-bottom:1px solid var(--line)}
header img{width:38px;height:38px;border-radius:10px}
header h1{font-size:21px;flex:1}header h1 span{color:var(--red)}
.iconbtn{width:42px;height:42px;border-radius:50%;background:var(--panel2);font-size:20px;display:flex;align-items:center;justify-content:center}
main{flex:1;overflow-y:auto;-webkit-overflow-scrolling:touch}
.searchbar{padding:12px 16px 4px}
.searchbar input{width:100%;background:var(--panel2);border:1px solid var(--line);border-radius:24px;padding:12px 16px;font-size:15px;outline:none}
.row{display:flex;align-items:center;gap:12px;padding:12px 16px;cursor:pointer;border-bottom:1px solid rgba(38,38,51,.5)}
.row:active{background:var(--panel)}
.avatar{width:52px;height:52px;border-radius:50%;flex:none;display:flex;align-items:center;justify-content:center;font-size:21px;font-weight:700;color:#fff;position:relative}
.avatar .dot{position:absolute;right:1px;bottom:1px;width:13px;height:13px;border-radius:50%;background:#2ecc71;border:2px solid var(--bg)}
.row .mid{flex:1;min-width:0}
.row .name{font-weight:600;font-size:16px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.row .sub{color:var(--muted);font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-top:2px}
.row .sub.typing{color:var(--red)}
.row .right{text-align:right;flex:none}
.row .time{color:var(--muted);font-size:12px}
.badge{background:var(--red);color:#fff;font-size:12px;font-weight:700;min-width:21px;height:21px;border-radius:11px;display:inline-flex;align-items:center;justify-content:center;padding:0 6px;margin-top:5px}
.empty{text-align:center;color:var(--muted);padding:48px 24px;line-height:1.6}
nav{display:flex;border-top:1px solid var(--line);background:var(--panel);padding-bottom:env(safe-area-inset-bottom)}
nav button{flex:1;padding:10px 0 8px;color:var(--muted);font-size:12px;display:flex;flex-direction:column;align-items:center;gap:3px;position:relative}
nav button .ic{font-size:22px;line-height:1}
nav button.on{color:var(--red)}
nav .nbadge{position:absolute;top:4px;right:calc(50% - 24px);background:var(--red);color:#fff;font-size:11px;font-weight:700;min-width:18px;height:18px;border-radius:9px;display:flex;align-items:center;justify-content:center;padding:0 5px}
/* Sohbet ekrani */
#chatview{position:fixed;inset:0;background:var(--bg);display:flex;flex-direction:column;z-index:20;max-width:760px;margin:0 auto}
#chathead{display:flex;align-items:center;gap:10px;padding:calc(10px + env(safe-area-inset-top)) 12px 10px;border-bottom:1px solid var(--line);background:var(--panel)}
#chathead .avatar{width:42px;height:42px;font-size:17px}
#chathead .mid{flex:1;min-width:0}
#chathead .name{font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
#chathead .sub{color:var(--muted);font-size:13px}
#chathead .sub.on{color:#2ecc71}
#msgs{flex:1;overflow-y:auto;padding:16px 12px;display:flex;flex-direction:column;gap:6px;-webkit-overflow-scrolling:touch}
.bubble{max-width:78%;padding:10px 13px;border-radius:18px;font-size:15px;line-height:1.4;word-wrap:break-word;white-space:pre-wrap}
.bubble.me{align-self:flex-end;background:linear-gradient(180deg,#f10d18,#c10710);border-bottom-right-radius:6px}
.bubble.them{align-self:flex-start;background:var(--panel2);border-bottom-left-radius:6px}
.bubble .who{font-size:12px;font-weight:700;color:#ff8a90;margin-bottom:3px}
.bubble .meta{font-size:11px;opacity:.75;text-align:right;margin-top:4px}
.bubble .ticks.read{color:#7cc7ff;opacity:1}
#composer{display:flex;gap:8px;align-items:flex-end;padding:10px 12px calc(10px + env(safe-area-inset-bottom));border-top:1px solid var(--line);background:var(--panel)}
#composer textarea{flex:1;background:var(--panel2);border:1px solid var(--line);border-radius:22px;padding:12px 16px;font-size:16px;outline:none;resize:none;max-height:120px}
#sendbtn{width:48px;height:48px;border-radius:50%;background:var(--red);color:#fff;font-size:20px;flex:none}
/* Modal / ayarlar */
.modal{position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:30;display:flex;align-items:flex-end;justify-content:center}
.sheet{background:var(--panel);width:100%;max-width:560px;max-height:88%;overflow-y:auto;border-radius:20px 20px 0 0;padding:20px 18px calc(20px + env(safe-area-inset-bottom))}
.sheet h2{font-size:19px;margin-bottom:14px}
.sheet input[type=text]{width:100%;background:var(--panel2);border:1px solid var(--line);border-radius:12px;padding:13px;margin-bottom:10px;font-size:16px;outline:none}
.pick{display:flex;align-items:center;gap:12px;padding:10px 4px;cursor:pointer}
.pick .avatar{width:44px;height:44px;font-size:17px}
.pick .mid{flex:1}.pick .sub{color:var(--muted);font-size:13px}
.check{width:26px;height:26px;border-radius:50%;border:2px solid var(--line);display:flex;align-items:center;justify-content:center;color:#fff;font-size:15px}
.check.on{background:var(--red);border-color:var(--red)}
.setbox{padding:20px 16px}
.setbox .avatar{width:84px;height:84px;font-size:34px;margin:0 auto 12px}
.setbox label{color:var(--muted);font-size:13px;display:block;margin:14px 0 6px}
.setbox input{width:100%;background:var(--panel2);border:1px solid var(--line);border-radius:12px;padding:13px;font-size:16px;outline:none}
.ghostbtn{width:100%;background:var(--panel2);border:1px solid var(--line);padding:14px;border-radius:12px;font-size:15px;font-weight:600;margin-top:12px}
.installhint{color:var(--muted);font-size:13px;line-height:1.6;margin-top:14px;text-align:center}
#toast{position:fixed;left:50%;bottom:96px;transform:translateX(-50%);background:#262633;color:#fff;padding:11px 18px;border-radius:24px;font-size:14px;z-index:50;opacity:0;pointer-events:none;transition:opacity .25s;max-width:90%;text-align:center}
#toast.show{opacity:1}
</style>
</head>
<body>
<div id="auth" class="hidden">
  <div class="authbox">
    <img src="icons/icon-192.png" alt="">
    <h1>Tayfun <span>Chat</span></h1>
    <p id="authsub">Hesabına giriş yap</p>
    <input id="a-display" type="text" placeholder="Görünen adın (örn. Tayfun)" class="hidden" autocomplete="name">
    <input id="a-user" type="text" placeholder="Kullanıcı adı" autocomplete="username" autocapitalize="none">
    <input id="a-pass" type="password" placeholder="Şifre" autocomplete="current-password">
    <button class="bigbtn" id="a-btn">Giriş Yap</button>
    <div class="err" id="a-err"></div>
    <div class="switch" id="a-switch">Hesabın yok mu? <b>Kayıt ol</b></div>
  </div>
</div>

<div id="app" class="hidden">
  <header>
    <img src="icons/icon-192.png" alt="">
    <h1>Tayfun <span>Chat</span></h1>
    <button class="iconbtn" id="newchat" title="Yeni sohbet">+</button>
  </header>
  <main>
    <section id="view-chats">
      <div class="searchbar"><input id="chatsearch" type="text" placeholder="Sohbet ara..."></div>
      <div id="chatlist"></div>
    </section>
    <section id="view-contacts" class="hidden">
      <div class="searchbar"><input id="usersearch" type="text" placeholder="Kullanıcı adı ile ara..."></div>
      <div id="userlist"></div>
    </section>
    <section id="view-settings" class="hidden">
      <div class="setbox">
        <div class="avatar" id="set-avatar"></div>
        <div style="text-align:center" id="set-username"></div>
        <label>Görünen ad</label><input id="set-display" type="text">
        <label>Durum yazısı</label><input id="set-status" type="text" placeholder="örn. Müsaitim">
        <button class="bigbtn" id="set-save">Kaydet</button>
        <button class="ghostbtn" id="installbtn">Ana Ekrana Ekle (Uygulama Gibi Kullan)</button>
        <p class="installhint" id="installhint"></p>
        <button class="ghostbtn" id="logout">Çıkış Yap</button>
      </div>
    </section>
  </main>
  <nav>
    <button data-view="chats" class="on"><span class="ic">💬</span>Sohbetler<span class="nbadge hidden" id="navbadge"></span></button>
    <button data-view="contacts"><span class="ic">👥</span>Kişiler</button>
    <button data-view="settings"><span class="ic">⚙️</span>Ayarlar</button>
  </nav>
</div>

<div id="chatview" class="hidden">
  <div id="chathead">
    <button class="iconbtn" id="backbtn">←</button>
    <div class="avatar" id="ch-avatar"></div>
    <div class="mid"><div class="name" id="ch-name"></div><div class="sub" id="ch-sub"></div></div>
    <button class="iconbtn hidden" id="addmember" title="Üye ekle">+</button>
  </div>
  <div id="msgs"></div>
  <div id="composer">
    <textarea id="msginput" rows="1" placeholder="Mesaj yaz..."></textarea>
    <button id="sendbtn">➤</button>
  </div>
</div>

<div class="modal hidden" id="modal"><div class="sheet" id="sheet"></div></div>
<div id="toast"></div>
<script>
'use strict';
const $=id=>document.getElementById(id);
let me=null, convs=[], openConv=null, lastMsgId=0, msgIds=new Set(), authMode='login';
let listTimer=null, msgTimer=null, typingSent=0, installPrompt=null;
const COLORS=['#e50914','#8e44ad','#2980b9','#16a085','#d35400','#c2185b','#5d4037','#00796b'];
function colorFor(s){let h=0;for(const c of s)h=(h*31+c.charCodeAt(0))>>>0;return COLORS[h%COLORS.length];}
function avatar(el,name,online){el.textContent=(name||'?').trim().charAt(0).toLocaleUpperCase('tr');
  el.style.background=colorFor(name||'?');
  el.querySelectorAll('.dot').forEach(d=>d.remove());
  if(online){const d=document.createElement('span');d.className='dot';el.appendChild(d);}}
function toast(t){const e=$('toast');e.textContent=t;e.classList.add('show');
  clearTimeout(e._t);e._t=setTimeout(()=>e.classList.remove('show'),2600);}
async function api(action,body){
  const r=await fetch('index.php?api='+action,{method:'POST',
    headers:{'Content-Type':'application/json','X-Requested-With':'fetch'},
    body:JSON.stringify(body||{})});
  const d=await r.json().catch(()=>({error:'Sunucu hatası'}));
  if(!r.ok)throw new Error(d.error||'Hata');
  return d;
}
function fmtTime(ts){const d=new Date(ts*1000),now=new Date();
  const hm=d.toLocaleTimeString('tr-TR',{hour:'2-digit',minute:'2-digit'});
  if(d.toDateString()===now.toDateString())return hm;
  const y=new Date(now-864e5);if(d.toDateString()===y.toDateString())return 'Dün';
  return d.toLocaleDateString('tr-TR',{day:'2-digit',month:'2-digit'});}
/* Kimlik */
function setAuthMode(m){authMode=m;
  $('a-display').classList.toggle('hidden',m==='login');
  $('a-btn').textContent=m==='login'?'Giriş Yap':'Kayıt Ol';
  $('authsub').textContent=m==='login'?'Hesabına giriş yap':'Yeni hesap oluştur';
  $('a-switch').innerHTML=m==='login'?'Hesabın yok mu? <b>Kayıt ol</b>':'Hesabın var mı? <b>Giriş yap</b>';
  $('a-err').textContent='';}
$('a-switch').onclick=()=>setAuthMode(authMode==='login'?'register':'login');
$('a-btn').onclick=async()=>{
  const body={username:$('a-user').value.trim().toLowerCase(),password:$('a-pass').value,
    display:$('a-display').value.trim()};
  try{const d=await api(authMode,body);me=d.me;enterApp();}
  catch(e){$('a-err').textContent=e.message;}};
$('a-pass').addEventListener('keydown',e=>{if(e.key==='Enter')$('a-btn').click();});
function enterApp(){$('auth').classList.add('hidden');$('app').classList.remove('hidden');
  fillSettings();refreshList();
  clearInterval(listTimer);listTimer=setInterval(refreshList,3000);}
function fillSettings(){if(!me)return;avatar($('set-avatar'),me.display,false);
  $('set-username').textContent='@'+me.username;
  $('set-display').value=me.display;$('set-status').value=me.status||'';}
$('logout').onclick=async()=>{try{await api('logout');}catch(e){}
  me=null;openConv=null;clearInterval(listTimer);clearInterval(msgTimer);
  $('app').classList.add('hidden');$('chatview').classList.add('hidden');
  $('auth').classList.remove('hidden');};
$('set-save').onclick=async()=>{try{
  const d=await api('profile',{display:$('set-display').value.trim(),status:$('set-status').value.trim()});
  me=d.me;fillSettings();toast('Kaydedildi');refreshList();}catch(e){toast(e.message);}};
/* Sekmeler */
document.querySelectorAll('nav button').forEach(b=>b.onclick=()=>{
  document.querySelectorAll('nav button').forEach(x=>x.classList.toggle('on',x===b));
  ['chats','contacts','settings'].forEach(v=>$('view-'+v).classList.toggle('hidden',v!==b.dataset.view));
  if(b.dataset.view==='contacts')searchUsers('');});
/* Sohbet listesi */
async function refreshList(){if(!me)return;
  try{const d=await api('list');convs=d.convs;me=d.me;renderList();
    if(openConv){const c=convs.find(x=>x.id===openConv.id);if(c){openConv=c;renderChatHead();}}
  }catch(e){if(/Giris/.test(e.message))$('logout').click();}}
function renderList(){
  const q=$('chatsearch').value.trim().toLocaleLowerCase('tr');
  const box=$('chatlist');box.textContent='';
  const items=convs.filter(c=>!q||c.title.toLocaleLowerCase('tr').includes(q));
  let totalUnread=0;convs.forEach(c=>totalUnread+=c.unread);
  const nb=$('navbadge');nb.textContent=totalUnread;nb.classList.toggle('hidden',!totalUnread);
  if(!items.length){box.innerHTML='<div class="empty">Henüz sohbet yok.<br>Kişiler sekmesinden birini bulup mesaj at.</div>';return;}
  for(const c of items){
    const row=document.createElement('div');row.className='row';
    const av=document.createElement('div');av.className='avatar';
    avatar(av,c.type==='group'?'👥':c.title,c.online);
    if(c.type==='group')av.style.background='#33333f';
    const mid=document.createElement('div');mid.className='mid';
    const nm=document.createElement('div');nm.className='name';nm.textContent=c.title;
    const sub=document.createElement('div');sub.className='sub';
    if(c.typing.length){sub.textContent='yazıyor...';sub.classList.add('typing');}
    else if(c.last)sub.textContent=(c.last.from===me.username?'Sen: ':'')+c.last.text;
    else sub.textContent=c.type==='group'?c.members.length+' üye':'Sohbeti başlat';
    mid.append(nm,sub);
    const right=document.createElement('div');right.className='right';
    const tm=document.createElement('div');tm.className='time';
    tm.textContent=c.last?fmtTime(c.last.ts):'';right.appendChild(tm);
    if(c.unread){const b=document.createElement('span');b.className='badge';
      b.textContent=c.unread;right.appendChild(document.createElement('br'));right.appendChild(b);}
    row.append(av,mid,right);row.onclick=()=>openChat(c);box.appendChild(row);}}
$('chatsearch').addEventListener('input',renderList);
/* Kisiler */
let searchT=null;
$('usersearch').addEventListener('input',e=>{clearTimeout(searchT);
  searchT=setTimeout(()=>searchUsers(e.target.value.trim()),300);});
async function searchUsers(q){
  try{const d=await api('search',{q});const box=$('userlist');box.textContent='';
    if(!d.users.length){box.innerHTML='<div class="empty">Kullanıcı bulunamadı.<br>Arkadaşın önce kayıt olmalı.</div>';return;}
    for(const u of d.users){const row=document.createElement('div');row.className='row';
      const av=document.createElement('div');av.className='avatar';avatar(av,u.display,u.online);
      const mid=document.createElement('div');mid.className='mid';
      const nm=document.createElement('div');nm.className='name';nm.textContent=u.display;
      const sub=document.createElement('div');sub.className='sub';
      sub.textContent='@'+u.username+(u.status?' · '+u.status:'')+(u.online?' · çevrimiçi':'');
      mid.append(nm,sub);row.append(av,mid);
      row.onclick=async()=>{try{const r=await api('start_dm',{user:u.username});
        await refreshList();openChat(r.conv);}catch(e){toast(e.message);}};
      box.appendChild(row);}
  }catch(e){toast(e.message);}}
/* Sohbet ekrani */
function renderChatHead(){if(!openConv)return;
  avatar($('ch-avatar'),openConv.type==='group'?'👥':openConv.title,openConv.online);
  if(openConv.type==='group')$('ch-avatar').style.background='#33333f';
  $('ch-name').textContent=openConv.title;
  const sub=$('ch-sub');
  if(openConv.typing.length){sub.textContent='yazıyor...';sub.className='sub on';}
  else if(openConv.type==='group'){sub.textContent=openConv.members.length+' üye';sub.className='sub';}
  else{sub.textContent=openConv.online?'çevrimiçi':'çevrimdışı';
    sub.className='sub'+(openConv.online?' on':'');}
  $('addmember').classList.toggle('hidden',openConv.type!=='group');}
function openChat(c){openConv=c;lastMsgId=0;msgIds=new Set();$('msgs').textContent='';
  $('chatview').classList.remove('hidden');renderChatHead();pollMsgs(true);
  clearInterval(msgTimer);msgTimer=setInterval(()=>pollMsgs(false),2000);
  setTimeout(()=>$('msginput').focus(),150);}
$('backbtn').onclick=()=>{openConv=null;clearInterval(msgTimer);
  $('chatview').classList.add('hidden');refreshList();};
function bubble(m){
  const b=document.createElement('div');
  b.className='bubble '+(m.from===me.username?'me':'them');b.dataset.id=m.id;
  if(openConv.type==='group'&&m.from!==me.username){
    const w=document.createElement('div');w.className='who';w.textContent=m.from;b.appendChild(w);}
  const t=document.createElement('span');t.textContent=m.text;b.appendChild(t);
  const meta=document.createElement('div');meta.className='meta';
  meta.textContent=new Date(m.ts*1000).toLocaleTimeString('tr-TR',{hour:'2-digit',minute:'2-digit'});
  if(m.from===me.username){const tk=document.createElement('span');tk.className='ticks';
    const read=m.read_by.some(u=>u!==me.username);
    tk.textContent=read?' ✓✓':' ✓';if(read)tk.classList.add('read');
    meta.appendChild(tk);}
  b.appendChild(meta);return b;}
async function pollMsgs(first){if(!openConv)return;
  try{const d=await api('messages',{conv:openConv.id,after:lastMsgId});
    openConv=d.conv;renderChatHead();
    const box=$('msgs');const nearBottom=box.scrollHeight-box.scrollTop-box.clientHeight<160;
    for(const m of d.messages){if(msgIds.has(m.id))continue;msgIds.add(m.id);
      lastMsgId=Math.max(lastMsgId,m.id);box.appendChild(bubble(m));}
    // okundu tiklerini guncelle
    box.querySelectorAll('.bubble.me').forEach(b=>{
      const rb=d.reads[b.dataset.id]||[];const tk=b.querySelector('.ticks');
      if(tk&&rb.some(u=>u!==me.username)){tk.textContent=' ✓✓';tk.classList.add('read');}});
    if(first||nearBottom)box.scrollTop=box.scrollHeight;
  }catch(e){}}
async function sendMsg(){const inp=$('msginput');const text=inp.value.trim();
  if(!text||!openConv)return;inp.value='';inp.style.height='auto';
  try{const d=await api('send',{conv:openConv.id,text});
    if(!msgIds.has(d.message.id)){msgIds.add(d.message.id);
      lastMsgId=Math.max(lastMsgId,d.message.id);
      $('msgs').appendChild(bubble(d.message));
      $('msgs').scrollTop=$('msgs').scrollHeight;}
    refreshList();
  }catch(e){toast(e.message);inp.value=text;}}
$('sendbtn').onclick=sendMsg;
$('msginput').addEventListener('keydown',e=>{
  if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();sendMsg();}});
$('msginput').addEventListener('input',e=>{
  e.target.style.height='auto';e.target.style.height=Math.min(e.target.scrollHeight,120)+'px';
  const now=Date.now();
  if(openConv&&now-typingSent>2500){typingSent=now;
    api('typing',{conv:openConv.id}).catch(()=>{});}});
</script>
<script>
'use strict';
/* Yeni sohbet / grup / uye ekleme */
function closeModal(){$('modal').classList.add('hidden');}
$('modal').addEventListener('click',e=>{if(e.target===$('modal'))closeModal();});
async function userPicker(title,btnText,onDone,needName){
  const sheet=$('sheet');sheet.textContent='';
  const h=document.createElement('h2');h.textContent=title;sheet.appendChild(h);
  let nameInput=null;
  if(needName){nameInput=document.createElement('input');nameInput.type='text';
    nameInput.placeholder='Grup adı';sheet.appendChild(nameInput);}
  const search=document.createElement('input');search.type='text';
  search.placeholder='Kullanıcı ara...';sheet.appendChild(search);
  const list=document.createElement('div');sheet.appendChild(list);
  const btn=document.createElement('button');btn.className='bigbtn';btn.textContent=btnText;
  sheet.appendChild(btn);
  const selected=new Set();
  async function load(q){
    const d=await api('search',{q});list.textContent='';
    if(!d.users.length){list.innerHTML='<div class="empty">Kullanıcı yok</div>';return;}
    for(const u of d.users){
      const row=document.createElement('div');row.className='pick';
      const av=document.createElement('div');av.className='avatar';avatar(av,u.display,u.online);
      const mid=document.createElement('div');mid.className='mid';
      const nm=document.createElement('div');nm.textContent=u.display;
      const sub=document.createElement('div');sub.className='sub';sub.textContent='@'+u.username;
      mid.append(nm,sub);
      const ck=document.createElement('div');ck.className='check'+(selected.has(u.username)?' on':'');
      ck.textContent=selected.has(u.username)?'✓':'';
      row.append(av,mid,ck);
      row.onclick=()=>{selected.has(u.username)?selected.delete(u.username):selected.add(u.username);
        ck.className='check'+(selected.has(u.username)?' on':'');
        ck.textContent=selected.has(u.username)?'✓':'';};
      list.appendChild(row);}}
  let t=null;search.addEventListener('input',()=>{clearTimeout(t);
    t=setTimeout(()=>load(search.value.trim()).catch(e=>toast(e.message)),300);});
  btn.onclick=async()=>{try{await onDone([...selected],nameInput?nameInput.value.trim():'');
    closeModal();}catch(e){toast(e.message);}};
  $('modal').classList.remove('hidden');
  load('').catch(e=>toast(e.message));
}
$('newchat').onclick=()=>{
  const sheet=$('sheet');sheet.textContent='';
  const h=document.createElement('h2');h.textContent='Yeni Sohbet';sheet.appendChild(h);
  const b1=document.createElement('button');b1.className='ghostbtn';
  b1.textContent='👤 Kişiyle Sohbet Başlat';
  b1.onclick=()=>userPicker('Kişi Seç','Sohbeti Başlat',async(sel)=>{
    if(sel.length!==1)throw new Error('Bir kişi seç');
    const r=await api('start_dm',{user:sel[0]});await refreshList();openChat(r.conv);},false);
  const b2=document.createElement('button');b2.className='ghostbtn';
  b2.textContent='👥 Grup Kur';
  b2.onclick=()=>userPicker('Grup Kur','Grubu Oluştur',async(sel,name)=>{
    const r=await api('create_group',{name,members:sel});
    await refreshList();openChat(r.conv);},true);
  sheet.append(b1,b2);$('modal').classList.remove('hidden');};
$('addmember').onclick=()=>{if(!openConv)return;
  userPicker('Üye Ekle','Ekle',async(sel)=>{
    for(const u of sel){const r=await api('add_member',{conv:openConv.id,user:u});
      openConv=r.conv;}
    renderChatHead();toast('Üye eklendi');},false);};
/* PWA kurulum */
window.addEventListener('beforeinstallprompt',e=>{e.preventDefault();
  installPrompt=e;$('installhint').textContent='Uygulamayı yüklemek için yukarıdaki butona bas.';});
window.addEventListener('appinstalled',()=>{installPrompt=null;
  $('installbtn').classList.add('hidden');
  $('installhint').textContent='Uygulama ana ekranına eklendi.';});
$('installbtn').onclick=async()=>{
  if(window.matchMedia('(display-mode: standalone)').matches||window.navigator.standalone){
    $('installhint').textContent='Uygulama zaten ana ekrandan açılıyor.';return;}
  if(!installPrompt){
    $('installhint').textContent=/iphone|ipad/i.test(navigator.userAgent)
      ?'iPhone: Safari paylaş butonuna bas, "Ana Ekrana Ekle" seç.'
      :'Chrome sağ üstteki üç noktaya bas, "Ana ekrana ekle" veya "Uygulamayı yükle" seç. Seçenek yoksa sayfayı yenileyip biraz kullan, sonra tekrar dene.';
    return;}
  const p=installPrompt;installPrompt=null;$('installbtn').disabled=true;
  try{await p.prompt();const c=await p.userChoice;
    $('installhint').textContent=c.outcome==='accepted'
      ?'Yükleniyor, bir dakika bekleyip ana ekranı kontrol et. İkon gelmezse telefon Ayarlar > Uygulamalar > Chrome > izinlerden ana ekran kısayolu iznini açıp tekrar dene.'
      :'Yükleme iptal edildi, sayfayı yenileyip tekrar deneyebilirsin.';
  }catch(err){$('installhint').textContent='Yükleme penceresi açılamadı. Chrome üç nokta menüsünden "Ana ekrana ekle"yi dene.';}
  $('installbtn').disabled=false;};
if(/iphone|ipad/i.test(navigator.userAgent)&&!window.navigator.standalone){
  $('installhint').textContent='iPhone: Safari paylaş butonuna bas, "Ana Ekrana Ekle" seç. Uygulama gibi açılır.';}
else if(!window.matchMedia('(display-mode: standalone)').matches){
  $('installhint').textContent='Android: Chrome menüsünden "Ana ekrana ekle / Uygulamayı yükle" seç.';}
if('serviceWorker' in navigator)navigator.serviceWorker.register('sw.js',{scope:'./'}).catch(()=>{});
/* Baslangic */
(async()=>{try{const d=await api('me');me=d.me;enterApp();}
  catch(e){$('auth').classList.remove('hidden');setAuthMode('login');}})();
</script>
</body>
</html>
