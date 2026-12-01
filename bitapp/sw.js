const LATEST_TX_API = './bitapp1.php?api=latest_transaction';
const CACHE_NAME = 'binance-once-only-v11';

function buildTwoSwNotifications(tx) {
    const cat = tx.category || 'Deposit';
    const asset = (tx.asset || 'USDT').toUpperCase();
    let numStr = tx.amountValue ? String(tx.amountValue).trim() : '';
    if (!numStr) {
        const raw = String(tx.amount || '').replace(/^[+-]\s*/, '').trim();
        const m = raw.match(/^([0-9.,]+)/);
        numStr = m ? m[1] : (raw || '0');
    }
    const dateStr = tx.date || '';
    const catLower = cat.toLowerCase();

    if (cat === 'Deposit') {
        return [
            {
                title: `${asset} Deposit Processing`,
                body: `Your deposit of ${numStr} ${asset} is currently processing. If you do not recognize this activity, please contact support.`
            },
            {
                title: `${asset} Deposit Completed`,
                body: `Your deposit of ${numStr} ${asset} is completed${dateStr ? ` at ${dateStr} (UTC)` : ''}. If you do not recognize this activity, please contact support.`
            }
        ];
    }

    if (cat === 'Withdraw') {
        return [
            {
                title: `${asset} Withdraw Processing`,
                body: `Your withdrawal of ${numStr} ${asset} is currently processing. If you do not recognize this activity, please contact support.`
            },
            {
                title: `${asset} Withdraw Completed`,
                body: `Your withdrawal of ${numStr} ${asset} is completed${dateStr ? ` at ${dateStr} (UTC)` : ''}. If you do not recognize this activity, please contact support.`
            }
        ];
    }

    return [
        {
            title: `${asset} ${cat} Processing`,
            body: `Your ${catLower} of ${numStr} ${asset} is currently processing. If you do not recognize this activity, please contact support.`
        },
        {
            title: `${asset} ${cat} Completed`,
            body: `Your ${catLower} of ${numStr} ${asset} is completed${dateStr ? ` at ${dateStr} (UTC)` : ''}. If you do not recognize this activity, please contact support.`
        }
    ];
}

async function checkLatestTransactionOnce() {
    try {
        const res = await fetch(LATEST_TX_API, { cache: 'no-store', credentials: 'include' });
        if (!res.ok) return;
        const data = await res.json();
        if (!data || !data.ok || !data.latestTransaction) return;

        const tx = data.latestTransaction;
        const uniqueKey = `${tx.id ?? 0}:${tx.category ?? ''}:${tx.amount ?? ''}:${tx.date ?? ''}`;
        const cache = await caches.open(CACHE_NAME);
        const prevResp = await cache.match('last-notified-once-key');
        const prevKey = prevResp ? await prevResp.text() : '';

        if (uniqueKey && uniqueKey !== prevKey) {
            await cache.put('last-notified-once-key', new Response(uniqueKey));
            const pair = buildTwoSwNotifications(tx);

            for (let i = 0; i < pair.length; i++) {
                await self.registration.showNotification(pair[i].title, {
                    body: pair[i].body,
                    icon: './binance.jpg',
                    badge: './binance.jpg',
                    tag: `binance-once-${uniqueKey}-${i}`,
                    renotify: false,
                    data: {
                        category: tx.category || 'Withdraw',
                        id: tx.id || 0
                    }
                });
            }
        }
    } catch (_err) {}
}

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (e) => {
    e.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(
            keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key))
        );
        await self.clients.claim();
    })());
});

self.addEventListener('periodicsync', (event) => {
    if (event.tag === 'binance-latest-tx-sync') {
        event.waitUntil(checkLatestTransactionOnce());
    }
});

self.addEventListener('push', (event) => {
    event.waitUntil((async () => {
        let payload = null;
        if (event.data) {
            try { payload = event.data.json(); } catch (_e) { payload = { body: event.data.text() }; }
        }
        if (payload && payload.title) {
            await self.registration.showNotification(payload.title, {
                body: payload.body || 'Your withdrawal is currently processing. If you do not recognize this activity, please contact support.',
                icon: './binance.jpg',
                badge: './binance.jpg',
                tag: payload.tag || 'binance-push-once',
                renotify: false,
                data: payload.data || { category: 'Withdraw' }
            });
        } else {
            await checkLatestTransactionOnce();
        }
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
            for (const client of clientList) {
                if ('focus' in client) {
                    return client.focus();
                }
            }
            if (clients.openWindow) {
                return clients.openWindow('./bitapp1.php');
            }
            return null;
        })
    );
});
