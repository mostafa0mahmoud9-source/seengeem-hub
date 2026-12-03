// اختبار بناء: مكتبة واتساب تتحمّل وتنشئ اتصالًا (بدون ربط) على نفس نسخة Node اللي في Electron 33
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
const WW = await import('@whiskeysockets/baileys');
const need = ['useMultiFileAuthState', 'fetchLatestBaileysVersion', 'Browsers', 'DisconnectReason'];
const miss = need.filter(k => !WW[k]);
const make = WW.default || WW.makeWASocket;
if (miss.length || typeof make !== 'function') { console.error('BAILEYS-CHECK-FAIL missing:', miss.join(',') || 'makeWASocket'); process.exit(1); }
const pkg = JSON.parse(fs.readFileSync(path.join(path.dirname(new URL(import.meta.resolve('@whiskeysockets/baileys')).pathname.replace(/^\/([A-Za-z]:)/, '$1')), '..', 'package.json'), 'utf8'));
console.log('baileys', pkg.version, 'node', process.version);
const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'bz-'));
const { state } = await WW.useMultiFileAuthState(dir);
const sock = make({ auth: state, browser: WW.Browsers.windows('Chrome'), getMessage: async () => undefined, printQRInTerminal: false, syncFullHistory: false, markOnlineOnConnect: false });
const fns = ['sendMessage', 'onWhatsApp', 'sendPresenceUpdate', 'presenceSubscribe', 'end'];
const bad = fns.filter(f => typeof sock[f] !== 'function');
if (bad.length || !sock.ev || typeof sock.ev.on !== 'function') { console.error('BAILEYS-CHECK-FAIL socket missing:', bad.join(',')); process.exit(1); }
setTimeout(() => { try { sock.end(undefined); } catch (e) { /* ignore */ } console.log('BAILEYS-CHECK-OK'); process.exit(0); }, 6000);
