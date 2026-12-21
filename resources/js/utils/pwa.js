import axios from 'axios';

// The installable app and its phone notifications (public/sw.js, NotificationController).
// The browser's install prompt comes once, early: it is kept here for the "Installer" buttons.

let installPrompt = null;
const listeners = new Set();
const notify = () => listeners.forEach((fn) => fn());

if (typeof window !== 'undefined') {
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        installPrompt = event;
        notify();
    });
    window.addEventListener('appinstalled', () => {
        installPrompt = null;
        notify();
    });
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {}));
    }
}

export const onPwaChange = (fn) => {
    listeners.add(fn);
    return () => listeners.delete(fn);
};

export const estInstallee = () => window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;
export const peutInstaller = () => !!installPrompt;
export const estIOS = () => /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

export async function installer() {
    if (!installPrompt) return false;
    installPrompt.prompt();
    const { outcome } = await installPrompt.userChoice;
    installPrompt = null;
    notify();
    return outcome === 'accepted';
}

export const pushSupporte = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

function cleVersOctets(base64) {
    const padding = '='.repeat((4 - (base64.length % 4)) % 4);
    const raw = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)));
}

/** Whether this device sends its notifications here: 'actif', 'inactif', 'refuse' or 'non_supporte'. */
export async function etatPush() {
    if (!pushSupporte()) return 'non_supporte';
    if (Notification.permission === 'denied') return 'refuse';
    const reg = await navigator.serviceWorker.getRegistration('/');
    const sub = await reg?.pushManager.getSubscription();
    return sub ? 'actif' : 'inactif';
}

export async function activerPush(clePublique) {
    const permission = await Notification.requestPermission();
    if (permission !== 'granted') return permission === 'denied' ? 'refuse' : 'inactif';
    const reg = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
    await navigator.serviceWorker.ready;
    let sub = await reg.pushManager.getSubscription();
    if (!sub) {
        sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: cleVersOctets(clePublique) });
    }
    const json = sub.toJSON();
    const encodings = window.PushManager.supportedContentEncodings || ['aes128gcm'];
    await axios.post(route('notifications.push.abonner'), {
        endpoint: json.endpoint,
        keys: json.keys,
        contentEncoding: encodings.includes('aes128gcm') ? 'aes128gcm' : 'aesgcm',
    });
    return 'actif';
}

export async function desactiverPush() {
    const reg = await navigator.serviceWorker.getRegistration('/');
    const sub = await reg?.pushManager.getSubscription();
    if (sub) {
        await axios.delete(route('notifications.push.desabonner'), { data: { endpoint: sub.endpoint } });
        await sub.unsubscribe();
    }
    return 'inactif';
}
