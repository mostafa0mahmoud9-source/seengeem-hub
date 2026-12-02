'use strict';
/**
 * محرك واتساب داخل تطبيق الأندرويد (Node.js Mobile) — احتياطي للكمبيوتر.
 * يسحب الرسائل من الموقع (/pull?src=mobile) فقط حين يكون الكمبيوتر غير جاهز (الموقع هو من يقرر).
 */
const fs = require('fs');
const os = require('os');
const path = require('path');
let channel = null, bridgeApp = null;
try { const b = require('bridge'); channel = b.channel; bridgeApp = b.app || null; } catch (e) { /* خارج التطبيق */ }

const CHANNELS = ['students', 'staff'];
const LABEL = { students: 'رقم الطلاب وأولياء الأمور', staff: 'رقم المدرسين والمتابعة' };
const sleep = ms => new Promise(r => setTimeout(r, ms));
const rnd = (a, b) => a + Math.floor(Math.random() * (b - a + 1));
function digits(v) { return String(v || '').split('@')[0].split(':')[0].replace(/\D/g, ''); }

let base = '';
try { if (bridgeApp && bridgeApp.datadir) base = bridgeApp.datadir(); } catch (e) { /* ignore */ }
if (!base) base = process.env.DATADIR || process.env.NODEJS_MOBILE_DATADIR || path.join(os.homedir() || os.tmpdir(), '.seengeem');
const sessDir = path.join(base, 'wa-sessions');
const cfgPath = path.join(base, 'wa-config.json');
try { fs.mkdirSync(sessDir, { recursive: true }); } catch (e) { /* ignore */ }

/* ───────── تحديث الأجزاء فقط (OTA): كود المحرك يتحدّث بملف صغير بدون تثبيت APK جديد ───────── */
const BUILD_REV = 0, BUILD_VER = globalThis.__SGB_BVER || '0.0.0';           // يضبطهم الـ workflow وقت بناء الـ APK
const OTA_URL = 'https://mostafa0mahmoud9-source.github.io/seengeem-hub/ota/';
const otaDir = path.join(base, 'ota');
const sha256 = b => require('crypto').createHash('sha256').update(b).digest('hex');
const verNum = v => String(v || '0').split('.').reduce((a, x) => a * 1000 + (parseInt(x, 10) || 0), 0);
function otaMeta() { try { return JSON.parse(fs.readFileSync(path.join(otaDir, 'meta.json'), 'utf8')); } catch (e) { return null; } }
function otaLaunch() {
  if (globalThis.__SGB_OTA) { return false; }
  try {
    const meta = otaMeta(), bf = path.join(otaDir, 'boot.json');
    if (!meta || !(meta.rev > BUILD_REV)) { return false; }
    let boot = {}; try { boot = JSON.parse(fs.readFileSync(bf, 'utf8')); } catch (e) { /* ignore */ }
    const tries = boot.rev === meta.rev ? boot.tries || 0 : 0;
    if (tries >= 3) { fs.rmSync(otaDir, { recursive: true, force: true }); return false; }   // فشل 3 مرات: نرجع للمدمج
    const src = fs.readFileSync(path.join(otaDir, 'engine.js'), 'utf8');
    if (sha256(src) !== meta.sha) { return false; }
    fs.writeFileSync(bf, JSON.stringify({ rev: meta.rev, tries: tries + 1 }));
    globalThis.__SGB_OTA = meta.rev; globalThis.__SGB_BVER = BUILD_VER;
    setTimeout(() => { try { fs.writeFileSync(bf, JSON.stringify({ rev: meta.rev, tries: 0 })); } catch (e) { /* ignore */ } }, 120000);
    const Module = require('module'), fn = __filename, m = new Module(fn, module.parent);
    m.filename = fn; m.paths = Module._nodeModulePaths(__dirname); m._compile(src, fn);
    return true;
  } catch (e) { globalThis.__SGB_OTA = undefined; return false; }
}
if (otaLaunch()) { return; }
async function otaCheck() {
  try {
    const r = await fetch(OTA_URL + 'ota.json?_t=' + Date.now(), { cache: 'no-store', signal: AbortSignal.timeout(20000) });
    if (!r.ok) return;
    const j = await r.json();
    if (verNum(j.min) > verNum(BUILD_VER)) { return; }   // يحتاج APK كامل (الواجهة تنبّه المستخدم)
    const cur = Math.max(BUILD_REV, (otaMeta() || {}).rev || 0, globalThis.__SGB_OTA || 0);
    if (!j.rev || j.rev <= cur) return;
    const fr = await fetch(OTA_URL + 'mobile-engine.js?_t=' + j.rev, { cache: 'no-store', signal: AbortSignal.timeout(60000) });
    if (!fr.ok) return;
    const buf = Buffer.from(await fr.arrayBuffer());
    if (sha256(buf) !== j.mobile_sha) return;
    fs.mkdirSync(otaDir, { recursive: true });
    fs.writeFileSync(path.join(otaDir, 'engine.js.tmp'), buf); fs.renameSync(path.join(otaDir, 'engine.js.tmp'), path.join(otaDir, 'engine.js'));
    fs.writeFileSync(path.join(otaDir, 'meta.json'), JSON.stringify({ rev: j.rev, sha: j.mobile_sha }));   // يُطبَّق عند فتح التطبيق/المحرك المرة الجاية
  } catch (e) { /* بدون إنترنت */ }
}
setTimeout(otaCheck, 20000); setInterval(otaCheck, 30 * 60 * 1000);

let cfg = { site: '', key: '', channels: { students: true, staff: true }, linked: {} };
try { cfg = Object.assign(cfg, JSON.parse(fs.readFileSync(cfgPath, 'utf8'))); } catch (e) { /* أول تشغيل */ }
cfg.linked = cfg.linked || {}; cfg.channels = Object.assign({ students: true, staff: true }, cfg.channels || {});
const save = () => { try { fs.writeFileSync(cfgPath, JSON.stringify(cfg)); } catch (e) { /* ignore */ } };

const S = {}, RT = {}, ATT = {};
let WW = null, QRCode = null;
const quiet = { level: 'silent', trace() {}, debug() {}, info() {}, warn() {}, error() {}, fatal() {}, child() { return quiet; } };
const LOGP = path.join(base, 'engine-log.txt');
function wlog(m) { try { fs.appendFileSync(LOGP, new Date().toISOString() + ' ' + m + '\n'); } catch (e) { /* ignore */ } }
function emit() { try { channel && channel.send('state', JSON.stringify(snapshot())); } catch (e) { /* ignore */ } }
function snapshot() {
  const o = { configured: !!(cfg.site && cfg.key), dir: base, channels: {} };
  CHANNELS.forEach(ch => { o.channels[ch] = Object.assign({ label: LABEL[ch], state: 'idle', qr: null, phone: '', error: '', pairCode: '' }, S[ch] || {}); });
  return o;
}
function setState(ch, patch) { S[ch] = Object.assign(S[ch] || { state: 'idle' }, patch); emit(); report(ch); }

async function api(p, opt) {
  const sep = p.indexOf('?') < 0 ? '?' : '&';
  const o = Object.assign({ cache: 'no-store', headers: opt && opt.body ? { 'Content-Type': 'text/plain' } : {}, signal: AbortSignal.timeout(25000) }, opt || {});
  const r = await fetch(cfg.site.replace(/\/$/, '') + '/wp-json/sgb/v1/' + p + sep + '_k=' + encodeURIComponent(cfg.key) + '&_t=' + Date.now(), o);
  if (!r.ok) throw new Error(p + ' → HTTP ' + r.status);
  return r.json();
}
function report(ch) {
  if (!cfg.site || !cfg.key || !S[ch]) return;
  api('gw-status', { method: 'POST', body: JSON.stringify({ src: 'mobile', channel: ch, state: S[ch].state, phone: S[ch].phone || '', error: S[ch].error || '' }) }).catch(() => {});
}

const PHASES = [
  { upto: 7, delay: [20, 45], every: 10, rest: [180, 300] }, { upto: 14, delay: [15, 35], every: 15, rest: [120, 240] },
  { upto: 30, delay: [10, 25], every: 20, rest: [120, 240] }, { upto: 1e9, delay: [7, 18], every: 20, rest: [120, 240] },
];

/* 2.9.11 إرسال آمن شبيه بالبشر: كتابة بطول يناسب الرسالة، وفواصل عشوائية طويلة، وراحات، وتوقف عند أي تحذير */
const SAFE_PHASES = [
  { upto: 7,  delay: [120, 240], every: [3, 5],  rest: [900, 1500] },
  { upto: 14, delay: [100, 210], every: [4, 6],  rest: [780, 1200] },
  { upto: 30, delay: [90, 200], every: [5, 8],  rest: [600, 1000] },
  { upto: 1e9, delay: [80, 180], every: [6, 9], rest: [540, 900] },
];
function safeDelayMs(ph, fails) {
  let ms = rnd(ph.delay[0], ph.delay[1]) * 1000 * (fails >= 2 ? 2 : 1);
  if (Math.random() < 0.08) { ms += rnd(180, 480) * 1000; }
  return ms;
}
async function humanType(sock, jid, body) {
  try {
    await sock.presenceSubscribe(jid);
    await sock.sendPresenceUpdate('available');
    await sleep(rnd(1200, 3500));
    const total = Math.min(20000, Math.max(2500, String(body || '').length * rnd(55, 85) + rnd(500, 2000)));
    let t = 0;
    while (t < total) {
      await sock.sendPresenceUpdate('composing', jid);
      const step = Math.min(total - t, rnd(2500, 6000)); await sleep(step); t += step;
      if (t < total && Math.random() < 0.35) { await sock.sendPresenceUpdate('paused', jid); await sleep(rnd(500, 1800)); }
    }
    await sock.sendPresenceUpdate('paused', jid);
    await sleep(rnd(300, 900));
  } catch (e) { /* ليست أساسية */ }
}
const RISK_RE = /rate-overlimit|forbidden|\b403\b|\b429\b|restrict|blocked|spam|too many/i;
function phaseOf(ch) { const t = cfg.linked[ch]; const d = t ? (Date.now() - t) / 86400000 : 0; return SAFE_PHASES.find(p => d < p.upto); }

async function startChannel(ch) {
  if (cfg.channels[ch] === false || (RT[ch] && RT[ch].client)) return;
  if (!WW) {
    let e1 = null;
    try { if (!globalThis.crypto) { globalThis.crypto = require('crypto').webcrypto; } } catch (e) { /* ignore */ }
    // النسخ الحديثة من Baileys بصيغة ESM: نستخدم import() أولًا (ثم require كاحتياطي للنسخ القديمة)
    try { WW = await import('@whiskeysockets/baileys'); } catch (e) { e1 = e; }
    if (!WW) { try { WW = require('@whiskeysockets/baileys'); } catch (e2) {
      const m1 = String((e1 && e1.message) || e1).slice(0, 230);
      const m2 = String((e2 && e2.message) || e2).slice(0, 80);
      wlog('load import: ' + (e1 && e1.stack || e1) + ' | require: ' + (e2 && e2.message || e2));
      setState(ch, { state: 'error', error: 'تعذر تحميل مكتبة واتساب (سيعاد المحاولة) [node ' + process.version + ']: ' + m1 + ' | ' + m2 });
      setTimeout(() => startChannel(ch), 30000);
      return;
    } }
  }
  if (!QRCode) { try { QRCode = require('qrcode'); } catch (e) { /* ignore */ } }
  const gen = ((RT[ch] && RT[ch].gen) || 0) + 1; const pairPhone = RT[ch] && RT[ch].pairPhone;
  RT[ch] = { client: null, gen, pairPhone };
  setState(ch, { state: 'starting', qr: null, error: '', pairCode: '' });
  try {
    const dir = path.join(sessDir, 'bd-' + ch); fs.mkdirSync(dir, { recursive: true });
    const { state, saveCreds } = await WW.useMultiFileAuthState(dir);
    let version; try { version = (await WW.fetchLatestBaileysVersion()).version; } catch (e) { /* default */ }
    const B = WW.Browsers;
    const sock = (WW.default || WW.makeWASocket)({
      auth: state, getMessage: async (key) => { try { const j = await api('msg-by-wa?wa_id=' + encodeURIComponent(key && key.id || '') + '&src=mobile'); if (j && j.body) return { conversation: j.body }; } catch (e) { /* fallback */ } return SENTMAP.get(key && key.id); }, logger: quiet, printQRInTerminal: false, syncFullHistory: false, markOnlineOnConnect: false,
      connectTimeoutMs: 60000, browser: B && B.ubuntu ? B.ubuntu('Chrome') : ['Ubuntu', 'Chrome', '22.04'], ...(version ? { version } : {}),
    });
    if (RT[ch].gen !== gen) { try { sock.end(undefined); } catch (e) { /* ignore */ } return; }
    RT[ch].client = sock;
    sock.ev.on('creds.update', saveCreds);
    // الردود الواردة: الموقع يتجاهلها طالما الكمبيوتر شغّال (لا تكرار)
    sock.ev.on('messages.update', ups => {
      try {
        for (const u of ups || []) {
          if (!u || !u.key || !u.key.fromMe || !u.update) continue;
          const st = Number(u.update.status);
          if (st >= 3 && u.key.id) RCPT.set(u.key.id, st >= 4 ? 'read' : 'delivered');
        }
        scheduleRcpt();
      } catch (e) { /* ignore */ }
    });
    sock.ev.on('messages.upsert', async ev => {
      try {
        if (ev.type !== 'notify') return;
        for (const m of ev.messages || []) {
          const jid = (m.key && m.key.remoteJid) || '';
          if (!m.message || m.key.fromMe || jid.endsWith('@g.us') || jid.endsWith('@broadcast') || jid.endsWith('@newsletter')) continue;
          const body = m.message.conversation || (m.message.extendedTextMessage && m.message.extendedTextMessage.text) || '';
          await api('incoming', { method: 'POST', body: JSON.stringify({ src: 'mobile', channel: ch, from: digits(m.key.senderPn || m.key.remoteJidAlt || jid), body }) });
        }
      } catch (e) { /* ignore */ }
    });
    let pairAsked = false;
    sock.ev.on('connection.update', async u => {
      if (!RT[ch] || RT[ch].gen !== gen) return;
      const { connection, lastDisconnect, qr } = u;
      if (qr) {
        if (RT[ch].pairPhone && !state.creds.registered) {
          if (!pairAsked) { pairAsked = true; try { const code = await sock.requestPairingCode(RT[ch].pairPhone); setState(ch, { state: 'qr', qr: null, pairCode: code, error: '' }); } catch (e) { setState(ch, { state: 'error', error: 'تعذر طلب كود الربط: ' + e.message }); } }
        } else {
          let img = null; try { img = QRCode ? await QRCode.toDataURL(qr, { width: 300, margin: 1 }) : null; } catch (e) { /* ignore */ }
          setState(ch, { state: 'qr', qr: img, pairCode: '', error: '' });
        }
      }
      if (connection === 'open') {
        const ph = digits(sock.user && sock.user.id); ATT[ch] = 0;
        if (!cfg.linked[ch]) { cfg.linked[ch] = Date.now(); save(); }
        setState(ch, { state: 'ready', qr: null, pairCode: '', phone: ph, error: '' });
        loop(ch, gen);
      }
      if (connection === 'close') {
        const code = lastDisconnect && lastDisconnect.error && lastDisconnect.error.output && lastDisconnect.error.output.statusCode;
        wlog(ch + ' close ' + code);
        if (code === ((WW.DisconnectReason && WW.DisconnectReason.loggedOut) || 401)) {
          try { fs.rmSync(dir, { recursive: true, force: true }); } catch (e) { /* ignore */ }
          delete cfg.linked[ch]; save();
          setState(ch, { state: 'disconnected', qr: null, phone: '', error: 'تم فصل الرقم من الهاتف، أعد الربط' }); restartLater(ch, gen, 3000);
        } else {
          ATT[ch] = (ATT[ch] || 0) + 1;
          if (S[ch] && S[ch].state === 'ready') setState(ch, { state: 'disconnected', error: 'انقطع الاتصال، جاري إعادة المحاولة' });
          restartLater(ch, gen, code === 515 || code === 428 ? 1000 : Math.min(30000, 3000 * ATT[ch]));
        }
      }
    });
  } catch (e) {
    ATT[ch] = (ATT[ch] || 0) + 1; wlog(ch + ' خطأ: ' + String(e && (e.stack || e.message) || e).slice(0, 500));
    setState(ch, { state: 'error', error: String(e && e.message || e).slice(0, 160) + ' (محاولة ' + ATT[ch] + ')' }); restartLater(ch, gen, 20000);
  }
}
function restartLater(ch, gen, ms) { setTimeout(async () => { if (!RT[ch] || RT[ch].gen !== gen) return; await stopChannel(ch); if (cfg.channels[ch] !== false) startChannel(ch); }, ms || 20000); }
async function stopChannel(ch) { const r = RT[ch]; if (r) { r.gen++; const c = r.client; r.client = null; if (c) { try { c.end(undefined); } catch (e) { /* ignore */ } } } }


/** سجل دائم على الجهاز لما اتبعت فعلًا: يمنع أي تكرار حتى لو الموقع سلّم نفس الرسالة تاني. */
let LEDGER = null, ledgerPath = '';
function ledgerLoad() {
  if (LEDGER) return LEDGER;
  LEDGER = { ids: {}, keys: {} };
  try { ledgerPath = path.join(base, 'sent-ledger.json'); LEDGER = Object.assign(LEDGER, JSON.parse(fs.readFileSync(ledgerPath, 'utf8'))); } catch (e) { /* أول مرة */ }
  return LEDGER;
}
function ledgerKey(it) { return digits(it.to_phone) + ':' + require('crypto').createHash('sha1').update(String(it.body || '')).digest('hex'); }
function ledgerSeen(it) {
  const L = ledgerLoad(), now = Date.now();
  if (L.ids[it.id] && now - L.ids[it.id] < 14 * 86400000) return true;
  const k = L.keys[ledgerKey(it)];
  return !!(k && now - k < 3 * 86400000);
}
function ledgerAdd(it) {
  const L = ledgerLoad(), now = Date.now();
  L.ids[it.id] = now; L.keys[ledgerKey(it)] = now;
  for (const m of ['ids', 'keys']) { for (const k of Object.keys(L[m])) { if (now - L[m][k] > 14 * 86400000) delete L[m][k]; } }
  try { fs.writeFileSync(ledgerPath, JSON.stringify(L)); } catch (e) { /* ignore */ }
}
const INFLIGHT = {};   // id -> وقت البدء (يمنع حلقتين من إرسال نفس الرسالة معًا)

// رسائل أُرسلت حديثًا: مطلوبة لإعادة الإرسال لو جهاز المستلم فشل في فك التشفير (وإلا تظهر «في انتظار هذه الرسالة»)

// 2.10.5: تأكيدات الاستلام تُجمَّع 20 ثانية قبل الإرسال للموقع (حتى يكون الموقع سجّل wa_id الرسالة أولًا) وتُعاد مرة لو فشل الطلب
const RCPT = new Map(); let rcptT = null;
function scheduleRcpt() {
  if (rcptT) return;
  rcptT = setTimeout(async () => {
    rcptT = null;
    const items = Array.from(RCPT.entries()).map(([wa_id, status]) => ({ wa_id, status }));
    RCPT.clear();
    if (!items.length || !cfg.site || !cfg.key) return;
    try { await api('ack-status', { method: 'POST', body: JSON.stringify({ src: 'mobile', items }) }); }
    catch (e) { for (const it of items) if (!RCPT.has(it.wa_id)) RCPT.set(it.wa_id, it.status); setTimeout(scheduleRcpt, 60000); }
  }, 20000);
}
const SENTMAP = new Map();
function rememberSent(msg) {
  try { if (msg && msg.key && msg.key.id && msg.message) { SENTMAP.set(msg.key.id, msg.message); if (SENTMAP.size > 500) SENTMAP.delete(SENTMAP.keys().next().value); } } catch (e) { /* ignore */ }
}
const ACKQ = [];
async function ackSent(id, wa) {
  for (let i = 0; i < 4; i++) {
    try { await api('ack', { method: 'POST', body: JSON.stringify({ id, ok: true, wa_id: wa }) }); return; } catch (e) { await sleep(2000 * (i + 1)); }
  }
  ACKQ.push({ id, wa });
}
async function flushAcks() {
  while (ACKQ.length) {
    const a = ACKQ[0];
    try { await api('ack', { method: 'POST', body: JSON.stringify({ id: a.id, ok: true, wa_id: a.wa }) }); ACKQ.shift(); } catch (e) { return; }
  }
}
async function loop(ch, gen) {
  let sentRun = 0, fails = 0, nextRest = rnd(4, 7);
  while (RT[ch] && RT[ch].gen === gen && RT[ch].client && S[ch] && S[ch].state === 'ready') {
    try {
      if (cfg.site && cfg.key) {
        await flushAcks();
        const items = await api('pull?channel=' + ch + '&src=mobile');
        for (const it of items) {
          if (INFLIGHT[it.id] && Date.now() - INFLIGHT[it.id] < 600000) { continue; }
          if (ledgerSeen(it)) { await ackSent(it.id, null); continue; }   // اتبعتت قبل كده: نؤكد للموقع ولا نرسل تاني
          INFLIGHT[it.id] = Date.now();
          if (!RT[ch] || RT[ch].gen !== gen || !RT[ch].client) return;
          const sock = RT[ch].client, ph = phaseOf(ch);
          try {
            let jid = digits(it.to_phone) + '@s.whatsapp.net';
            if (!it.known) { const res = await sock.onWhatsApp(digits(it.to_phone)); const hit = res && res[0]; if (!hit || !hit.exists) throw new Error('الرقم غير مسجل على واتساب'); jid = hit.jid; }
            await humanType(sock, jid, it.body);
            const msg = await sock.sendMessage(jid, { text: it.body });
            sentRun++; fails = 0; ledgerAdd(it); rememberSent(msg);
            await ackSent(it.id, msg && msg.key && msg.key.id);
          } catch (e) {
            const m = String(e && e.message || e); if (RISK_RE.test(m)) { fails = 99; } else if (m.indexOf('غير مسجل') < 0) fails++;
            await api('ack', { method: 'POST', body: JSON.stringify({ id: it.id, ok: false, error: m.slice(0, 200) }) }).catch(() => {});
          }
          if (fails >= 4) { setState(ch, { error: 'توقف مؤقت لتكرار الفشل (نصف ساعة)' }); const long = fails >= 99; fails = 0; await sleep((long ? 6 * 60 : 30) * 60000); setState(ch, { error: '' }); break; }
          await sleep(safeDelayMs(ph, fails));
          if (sentRun > 0 && sentRun >= nextRest) { nextRest = sentRun + rnd(ph.every[0], ph.every[1]); await sleep(rnd(ph.rest[0], ph.rest[1]) * 1000); }
        }
      }
    } catch (e) { /* مشكلة اتصال مؤقتة */ }
    await sleep(30000); // الموبايل احتياطي: فحص كل 30 ثانية
  }
}

async function logout(ch) {
  const r = RT[ch]; if (r && r.client) { try { await r.client.logout(); } catch (e) { /* ignore */ } }
  await stopChannel(ch);
  try { fs.rmSync(path.join(sessDir, 'bd-' + ch), { recursive: true, force: true }); } catch (e) { /* ignore */ }
  delete cfg.linked[ch]; save(); if (RT[ch]) RT[ch].pairPhone = '';
  setState(ch, { state: 'idle', qr: null, phone: '', pairCode: '' });
  if (cfg.channels[ch] !== false) startChannel(ch);
}
async function pair(ch, phone) {
  const p = digits(phone); if (p.length < 8) { setState(ch, { error: 'اكتب الرقم بالصيغة الدولية مثل 201001234567' }); return; }
  await stopChannel(ch); RT[ch] = Object.assign(RT[ch] || { gen: 0 }, { pairPhone: p }); await startChannel(ch);
}

function onMsg(raw) {
  let m = {}; try { m = typeof raw === 'string' ? JSON.parse(raw) : (raw || {}); } catch (e) { return; }
  const ch = CHANNELS.includes(m.ch) ? m.ch : '';
  if (m.cmd === 'config') {
    const changed = m.site !== cfg.site || m.key !== cfg.key; cfg.site = String(m.site || '').trim(); cfg.key = String(m.key || '').trim(); save();
    if (changed) CHANNELS.forEach((c, i) => { if (!RT[c] || !RT[c].client) setTimeout(() => startChannel(c), 500 + i * 15000); });
  } else if (m.cmd === 'status') emit();
  else if (m.cmd === 'connect' && ch) { cfg.channels[ch] = true; save(); stopChannel(ch).then(() => startChannel(ch)); }
  else if (m.cmd === 'logout' && ch) logout(ch);
  else if (m.cmd === 'pair' && ch) pair(ch, m.phone);
}
if (channel) channel.addListener('cmd', onMsg);
wlog('engine started, dir=' + base);
CHANNELS.forEach(c => { S[c] = { state: 'idle' }; });
if (cfg.site && cfg.key) CHANNELS.forEach((c, i) => setTimeout(() => startChannel(c), 3000 + i * 15000));
setInterval(() => CHANNELS.forEach(c => { if (S[c] && S[c].state !== 'idle') report(c); }), 60000);
setInterval(emit, 5000);
