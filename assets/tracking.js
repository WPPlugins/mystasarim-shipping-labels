(function () {
  "use strict";
  let stopped = false;
  window.addEventListener("pagehide", () => {
    stopped = true;
  });
  window.addEventListener("pageshow", () => {
    stopped = false;
  });
  function watch(card) {
    if (card.dataset.live !== "yes") return;
    let failures = 0;
    async function poll() {
      if (stopped || !card.isConnected) return;
      if (document.visibilityState === "hidden") {
        setTimeout(poll, 30000);
        return;
      }
      try {
        const body = new FormData();
        body.set("action", "wcyk_tracking_state");
        body.set("order_id", card.dataset.order);
        body.set("nonce", card.dataset.nonce);
        const response = await fetch(card.dataset.url, {
          method: "POST",
          body,
          credentials: "same-origin",
        });
        if (response.status === 403 || response.status === 409) {
          const hint = card.querySelector(".wcyk-live-check");
          if (hint) hint.textContent = "Yenileme durduruldu";
          return;
        }
        const payload = await response.json();
        if (!payload.success) throw new Error("state");
        failures = 0;
        if (payload.data.fingerprint !== card.dataset.fingerprint) {
          const template = document.createElement("template");
          template.innerHTML = payload.data.html;
          const next = template.content.querySelector("[data-wcyk-tracking]");
          if (next) {
            card.replaceWith(next);
            card = next;
          }
        }
        const hint = card.querySelector(".wcyk-live-check");
        if (hint)
          hint.textContent =
            "● Son kontrol " +
            new Date().toLocaleTimeString("tr-TR", {
              hour: "2-digit",
              minute: "2-digit",
            });
      } catch (e) {
        failures++;
        if (failures >= 3) {
          const hint = card.querySelector(".wcyk-live-check");
          if (hint) hint.textContent = "Durum için sayfayı yenileyin";
          return;
        }
      }
      setTimeout(poll, 30000);
    }
    setTimeout(poll, 30000);
  }
  function setup() {
    document.querySelectorAll("[data-wcyk-tracking]").forEach(watch);
  }
  if (document.readyState === "loading")
    document.addEventListener("DOMContentLoaded", setup);
  else setup();
})();
