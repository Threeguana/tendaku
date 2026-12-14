import Echo from "laravel-echo";
import Pusher from "pusher-js";

let echo = null;
let echoKey = null;

/** Langganan aktif: key -> nama kanal. */
const subscriptions = new Map();

let refreshTimer = null;
let refreshing = false;
let refreshPending = false;
let lastPageRefreshAt = 0;

/**
 * Baca konfigurasi realtime dari elemen di halaman (tanpa secret).
 */
function readConfig(selector) {
    const element = document.querySelector(selector);

    if (!element) {
        return null;
    }

    try {
        return JSON.parse(element.dataset[keyFor(selector)] ?? "{}");
    } catch (error) {
        return null;
    }
}

function keyFor(selector) {
    return selector === "[data-realtime]"
        ? "realtime"
        : "customerRealtime";
}

/**
 * Satu koneksi Echo dipakai bersama oleh bell vendor dan halaman customer.
 */
function ensureEcho(config) {
    const key = String(config?.key ?? "");

    if (!key) {
        return null;
    }

    if (echo && echoKey === key) {
        return echo;
    }

    if (echo) {
        try {
            echo.disconnect();
        } catch (error) {
            // Abaikan; koneksi lama akan diganti.
        }
    }

    subscriptions.clear();

    if (!window.Pusher) {
        window.Pusher = Pusher;
    }

    echo = new Echo({
        broadcaster: "pusher",
        key,
        cluster: config.cluster || "mt1",
        forceTLS: true,
        enabledTransports: ["ws", "wss"],
    });

    echoKey = key;
    window.Echo = echo;

    return echo;
}

function disconnectSubscription(key) {
    const current = subscriptions.get(key);

    if (!current) {
        return;
    }

    if (echo) {
        try {
            echo.leave(current);
        } catch (error) {
            // Abaikan; kanal mungkin sudah terlepas.
        }
    }

    subscriptions.delete(key);
}

/**
 * Berlangganan kanal privat. Listener hanya dipasang sekali per kanal.
 */
function subscribe(key, channelName, config, bind) {
    if (subscriptions.get(key) === channelName) {
        return;
    }

    disconnectSubscription(key);

    if (!config?.enabled) {
        return;
    }

    const instance = ensureEcho(config);

    if (!instance) {
        return;
    }

    const channel = instance.private(channelName);

    bind(channel);
    subscriptions.set(key, channelName);
}

function connectVendor() {
    const config = readConfig("[data-realtime]");
    const vendorId = Number(config?.vendorId ?? 0);

    if (!config?.enabled || !config?.key || !vendorId) {
        disconnectSubscription("vendor");
        return;
    }

    subscribe("vendor", `vendor.${vendorId}`, config, (channel) => {
        channel.listen(".notification.ping", () => {
            window.Livewire?.dispatch("notifications:refresh");
        });
    });
}

/**
 * Halaman yang menampilkan detail sewa boleh minta render ulang saat ping masuk.
 */
function customerRefreshTarget() {
    return document.querySelector("[data-customer-realtime-refresh]");
}

function isCustomerChannelConnected() {
    const state = echo?.connector?.pusher?.connection?.state;

    return subscriptions.has("customer") && state === "connected";
}

function currentPageMatches(payload) {
    const target = customerRefreshTarget();

    if (!target) {
        return false;
    }

    const pageCode = target.dataset.bookingCode;
    const eventCode = payload?.booking_code;

    return !pageCode || !eventCode || pageCode === eventCode;
}

function performPageRefresh() {
    if (refreshing) {
        refreshPending = true;
        return;
    }

    lastPageRefreshAt = Date.now();
    refreshing = true;

    if (typeof window.Livewire?.navigate === "function") {
        window.Livewire.navigate(window.location.href, {
            preserveScroll: true,
        });

        // Jaring pengaman bila event livewire:navigated tidak terpanggil.
        window.setTimeout(() => {
            refreshing = false;
            flushPendingRefresh();
        }, 4000);

        return;
    }

    window.location.reload();
}

function flushPendingRefresh() {
    if (!refreshPending || document.visibilityState === "hidden") {
        return;
    }

    refreshPending = false;
    performPageRefresh();
}

function schedulePageRefresh(payload = {}) {
    if (!currentPageMatches(payload)) {
        return;
    }

    // Hindari dua ping beruntun (mis. rental + payment) memicu dua kali muat.
    if (Date.now() - lastPageRefreshAt < 2000) {
        return;
    }

    if (document.visibilityState === "hidden" || refreshing) {
        refreshPending = true;
        return;
    }

    window.clearTimeout(refreshTimer);

    refreshTimer = window.setTimeout(() => {
        if (document.visibilityState === "hidden") {
            refreshPending = true;
            return;
        }

        performPageRefresh();
    }, 350);
}

function connectCustomer() {
    const config = readConfig("[data-customer-realtime]");
    const customerId = Number(config?.customerId ?? 0);

    if (!config?.enabled || !config?.key || !customerId) {
        disconnectSubscription("customer");
        return;
    }

    subscribe("customer", `customer.${customerId}`, config, (channel) => {
        channel.listen(".rental.ping", (payload = {}) => {
            window.dispatchEvent(
                new CustomEvent("customer:realtime", { detail: payload }),
            );
            window.Livewire?.dispatch("customer:refresh");

            schedulePageRefresh(payload);
        });
    });
}

/**
 * Fallback polling saat Pusher belum/tidak terhubung. Halaman tetap tampil
 * segar tanpa menunggu pengguna memuat ulang manual.
 */
let pollTimer = null;

function isUserEditing() {
    const active = document.activeElement;

    return (
        active instanceof HTMLElement &&
        ["INPUT", "TEXTAREA", "SELECT"].includes(active.tagName)
    );
}

function setupPolling() {
    window.clearInterval(pollTimer);
    pollTimer = null;

    const target = customerRefreshTarget();
    const seconds = Number(target?.dataset.customerPoll ?? 0);

    if (!target || !seconds) {
        return;
    }

    pollTimer = window.setInterval(() => {
        if (document.visibilityState === "hidden" || isUserEditing()) {
            return;
        }

        if (isCustomerChannelConnected()) {
            return;
        }

        if (Date.now() - lastPageRefreshAt < 5000) {
            return;
        }

        schedulePageRefresh({});
    }, seconds * 1000);
}

function connectAll() {
    connectVendor();
    connectCustomer();
    setupPolling();
}

document.addEventListener("DOMContentLoaded", connectAll);
document.addEventListener("livewire:navigated", connectAll);

document.addEventListener("livewire:navigated", () => {
    refreshing = false;
    flushPendingRefresh();
});

document.addEventListener("visibilitychange", () => {
    if (document.visibilityState === "visible") {
        flushPendingRefresh();
    }
});
