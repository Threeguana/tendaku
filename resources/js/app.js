import { createIcons } from "lucide";
import * as icons from "./lucide-icons.js";
import "./realtime.js";
import "./components/smooth-scroll.js";
import "./components/form-draft.js";
import "./components/location-picker.js";
import "./components/address-autofill.js";
import "./pages/customer/booking-status.js";
import "./pages/customer/booking-create.js";
import "./pages/customer/package-checkout.js";
import "../css/components/location-picker.css";
import "../css/pages/customer/booking-status.css";
import "../css/pages/customer/booking-receipt.css";
import "../css/pages/customer/booking-create.css";
import "../css/components/footer.css";

let renderTimeout = null;

function renderLucideIcons() {
    if (renderTimeout) return;
    renderTimeout = requestAnimationFrame(() => {
        createIcons({ icons });
        renderTimeout = null;
    });
}

window.renderLucideIcons = renderLucideIcons;

document.addEventListener("DOMContentLoaded", () => {
    renderLucideIcons();
});

// Livewire v3 hooks
document.addEventListener("livewire:navigated", () => {
    renderLucideIcons();
});

document.addEventListener("livewire:init", () => {
    if (window.Livewire) {
        Livewire.hook("commit", ({ succeed }) => {
            succeed(() => {
                renderLucideIcons();
            });
        });
    }
});
