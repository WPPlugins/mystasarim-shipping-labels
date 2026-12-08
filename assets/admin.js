(function () {
  "use strict";
  function placeShippingPanel() {
    const orderData = document.getElementById("woocommerce-order-data");
    const shippingPanel = document.getElementById("wcyk_box");
    // WordPress may restore the panel to its old sidebar position before this runs.
    if (
      orderData &&
      shippingPanel &&
      orderData.nextElementSibling !== shippingPanel
    ) {
      orderData.after(shippingPanel);
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", placeShippingPanel, {
      once: true,
    });
  } else {
    placeShippingPanel();
  }

  document.addEventListener("click", async function (event) {
    const copy = event.target.closest(".wcyk-copy-tracking");
    if (copy) {
      const result = copy.closest(".wcyk-box").querySelector(".wcyk-result");
      try {
        await navigator.clipboard.writeText(copy.dataset.tracking);
        result.textContent = "Takip numarası kopyalandı.";
      } catch (error) {
        result.textContent =
          "Otomatik kopyalama kullanılamıyor. Takip numarasını seçip kopyalayabilirsiniz.";
      }
      return;
    }
    const button = event.target.closest(".wcyk-action");
    if (!button) return;
    const box = button.closest(".wcyk-box");
    if (
      ["cancel", "relay_cancel"].includes(button.dataset.op) &&
      !window.confirm(
        "Kargo çıkışı engellensin mi? Sipariş ve ödeme iptal edilmez.",
      )
    )
      return;
    const buttons = box.querySelectorAll("button");
    const result = box.querySelector(".wcyk-result");
    buttons.forEach((b) => {
      b.disabled = true;
    });
    result.textContent =
      button.dataset.op === "manual_save"
        ? "Kargo kaydediliyor…"
        : "Kargo işlemi sürüyor…";
    const data = new FormData();
    data.set("action", "wcyk_order_action");
    data.set("order_id", box.dataset.order);
    data.set("nonce", box.dataset.nonce);
    data.set("op", button.dataset.op);
    data.set("waybill", box.querySelector(".wcyk-waybill")?.value || "");
    data.set("relay_desi", box.querySelector(".wcyk-relay-desi")?.value || "1");
    if (button.dataset.op === "manual_save") {
      for (const field of ["carrier", "number", "url", "status", "rules"])
        data.set(
          "manual_" + field,
          box.querySelector(".wcyk-manual-" + field).value,
        );
      if (box.querySelector(".wcyk-manual-notify").checked)
        data.set("manual_notify", "1");
    }
    try {
      const response = await fetch(box.dataset.url, {
        method: "POST",
        body: data,
        credentials: "same-origin",
      });
      const payload = await response.json();
      result.textContent =
        payload.data?.message ||
        "İşlem tamamlanamadı; sipariş notunu kontrol edin.";
      if (payload.success) window.location.reload();
    } catch (error) {
      result.textContent =
        "Yanıt alınamadı. Yeniden oluşturmadan önce durumu sorgulayın.";
    } finally {
      buttons.forEach((b) => {
        b.disabled = false;
      });
    }
  });
  document.addEventListener("change", function (event) {
    const box = event.target.closest(".wcyk-box");
    if (!box) return;
    const preset = box.querySelector(".wcyk-carrier-preset");
    if (!preset) return;
    if (event.target === preset) {
      box.querySelector(".wcyk-manual-carrier").value = preset.value;
      box.querySelector(".wcyk-manual-url").value = "";
    }
    if (
      event.target === preset ||
      event.target.matches(".wcyk-manual-number")
    ) {
      const template = preset.selectedOptions[0]?.dataset.template,
        number = box.querySelector(".wcyk-manual-number").value;
      if (template && number)
        box.querySelector(".wcyk-manual-url").value = template.replace(
          "{number}",
          encodeURIComponent(number),
        );
    }
  });
})();
