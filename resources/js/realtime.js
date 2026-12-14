import Echo from "laravel-echo";
import Pusher from "pusher-js";

let echo = null;
let subscribedChannel = null;

/**
 * Baca konfigurasi realtime dari elemen bell (tanpa secret).
 */
function readConfig() {
    const element = document.querySelector("[data-realtime]");

    if (!element) {
        return null;
    }

    try {
        return JSON.parse(element.dataset.realtime ?? "{}");
    } catch (error) {
        return null;
    }
}

/**
 * Lepas langganan kanal vendor sebelumnya.
 */
function disconnect() {
    if (echo && subscribedChannel) {
        echo.leave(subscribedChannel);
    }

    subscribedChannel = null;
}

/**
 * Berlangganan kanal privat vendor dan minta bell refresh saat ping masuk.
 */
function connect() {
    const config = readConfig();

    if (!config?.enabled || !config?.key || !config?.vendorId) {
        disconnect();
        return;
    }

    if (!echo) {
        window.Pusher = Pusher;

        echo = new Echo({
            broadcaster: "pusher",
            key: config.key,
            cluster: config.cluster || "mt1",
            forceTLS: true,
            enabledTransports: ["ws", "wss"],
        });

        window.Echo = echo;
    }

    const channelName = `vendor.${config.vendorId}`;

    if (subscribedChannel === channelName) {
        return;
    }

    disconnect();

    subscribedChannel = channelName;

    echo.private(channelName).listen(".notification.ping", () => {
        window.Livewire?.dispatch("notifications:refresh");
    });
}

document.addEventListener("DOMContentLoaded", connect);
document.addEventListener("livewire:navigated", connect);
