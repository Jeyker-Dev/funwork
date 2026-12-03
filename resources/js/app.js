import sort from '@alpinejs/sort'
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import createAskStream from './ask-stream'

Alpine.plugin(sort)
Alpine.data('askStream', createAskStream)

if (import.meta.env.VITE_REVERB_APP_KEY) {
    window.Pusher = Pusher;

    window.Echo = new Echo({
        broadcaster: 'reverb',
        key: import.meta.env.VITE_REVERB_APP_KEY,
        wsHost: import.meta.env.VITE_REVERB_HOST,
        wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
        wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}

if ('serviceWorker' in navigator && ! window.__funworkPushMessageListenerRegistered) {
    window.__funworkPushMessageListenerRegistered = true;

    navigator.serviceWorker.addEventListener('message', (event) => {
        if (event.data?.type === 'funwork:notification-received') {
            window.Livewire?.dispatch('notification-received');
        }
    });
}
