(function () {
  "use strict";
  let count = Date.now();
  function setup() {
    const root = document.querySelector(".wcyk-settings");
    if (!root) return;
    const tabs = Array.from(root.querySelectorAll("[data-wcyk-tab]")),
      panels = Array.from(root.querySelectorAll("[data-wcyk-panel]"));
    const legacy = {
      "wcyk-shopphp": "entegra",
      "wcyk-section-2": "invoice",
      "wcyk-yurtici": "api",
      "wcyk-carriers": "api",
      "wcyk-relay": "api",
    };
    function select(id, remember) {
      if (!tabs.some((t) => t.dataset.wcykTab === id)) id = "general";
      for (const t of tabs) {
        const active = t.dataset.wcykTab === id;
        t.setAttribute("aria-selected", String(active));
        t.tabIndex = active ? 0 : -1;
      }
      for (const p of panels) p.hidden = p.dataset.wcykPanel !== id;
      if (remember) history.replaceState(null, "", "#wcyk-" + id);
      root.dataset.activeTab = id;
    }
    const hash = location.hash.slice(1);
    select(legacy[hash] || hash.replace(/^wcyk-/, ""), false);
    tabs.forEach((tab, index) => {
      tab.addEventListener("click", () => select(tab.dataset.wcykTab, true));
      tab.addEventListener("keydown", (e) => {
        let next;
        if (e.key === "ArrowDown" || e.key === "ArrowRight")
          next = (index + 1) % tabs.length;
        if (e.key === "ArrowUp" || e.key === "ArrowLeft")
          next = (index - 1 + tabs.length) % tabs.length;
        if (e.key === "Home") next = 0;
        if (e.key === "End") next = tabs.length - 1;
        if (next !== undefined) {
          e.preventDefault();
          tabs[next].focus();
          select(tabs[next].dataset.wcykTab, true);
        }
      });
    });
    setupFieldSorting(root);
    const carrierTabs = Array.from(
      root.querySelectorAll("[data-wcyk-api-tab]"),
    );
    const carrierPanels = root.querySelectorAll("[data-wcyk-api-panel]");
    function selectCarrier(code, remember = false) {
      if (!carrierTabs.some((tab) => tab.dataset.wcykApiTab === code))
        code = "yurtici";
      for (const tab of carrierTabs) {
        const active = tab.dataset.wcykApiTab === code;
        tab.setAttribute("aria-selected", String(active));
        tab.tabIndex = active ? 0 : -1;
      }
      for (const panel of carrierPanels)
        panel.hidden = panel.dataset.wcykApiPanel !== code;
      if (remember) history.replaceState(null, "", "#wcyk-api-" + code);
    }
    const legacyCarrier = {
      "wcyk-yurtici": "yurtici",
      "wcyk-relay": "hepsijet-entegrasyon",
      "wcyk-carriers": "shared",
    };
    if (hash.startsWith("wcyk-api-")) select("api", false);
    selectCarrier(legacyCarrier[hash] || hash.replace(/^wcyk-api-/, ""));
    carrierTabs.forEach((tab, index) => {
      tab.addEventListener("click", () =>
        selectCarrier(tab.dataset.wcykApiTab, true),
      );
      tab.addEventListener("keydown", (event) => {
        const last = carrierTabs.length - 1;
        const next = {
          ArrowRight: (index + 1) % carrierTabs.length,
          ArrowLeft: index ? index - 1 : last,
          Home: 0,
          End: last,
        }[event.key];
        if (next === undefined) return;
        event.preventDefault();
        carrierTabs[next].focus();
        selectCarrier(carrierTabs[next].dataset.wcykApiTab, true);
      });
    });
  }
  function setupFieldSorting(root) {
    let dragging = null,
      source = null,
      original = [],
      dropped = false;
    function commit(list) {
      Array.from(list.children).forEach((row, index) => {
        const input = row.querySelector('input[type="hidden"]');
        input.value = String((index + 1) * 10);
      });
      list
        .querySelector("input")
        ?.dispatchEvent(new Event("change", { bubbles: true }));
      const status = list.nextElementSibling;
      if (status)
        status.textContent =
          "Alan sırası değişti. Değişiklikleri kaydet düğmesine basın.";
    }
    function move(row, direction) {
      const list = row.parentElement,
        target =
          direction < 0 ? row.previousElementSibling : row.nextElementSibling;
      if (!target) return;
      if (direction < 0) list.insertBefore(row, target);
      else list.insertBefore(target, row);
      commit(list);
      row.querySelector(".wcyk-field-handle").focus();
    }
    root.querySelectorAll(".wcyk-field-sort").forEach((list) => {
      list.addEventListener("dragstart", (e) => {
        const row = e.target.closest(".wcyk-field-item");
        if (!row || row.parentElement !== list) return;
        dragging = row;
        source = list;
        original = Array.from(list.children);
        dropped = false;
        e.dataTransfer.effectAllowed = "move";
        e.dataTransfer.setData("text/plain", list.dataset.fieldGroup);
        row.classList.add("wcyk-dragging");
      });
      list.addEventListener("dragover", (e) => {
        if (!dragging || source !== list) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = "move";
        const target = e.target.closest(".wcyk-field-item");
        if (target && target !== dragging) {
          const bounds = target.getBoundingClientRect();
          list.insertBefore(
            dragging,
            e.clientY < bounds.top + bounds.height / 2
              ? target
              : target.nextElementSibling,
          );
        }
      });
      list.addEventListener("drop", (e) => {
        if (!dragging || source !== list) return;
        e.preventDefault();
        dropped = true;
        if (
          Array.from(list.children).some(
            (row, index) => row !== original[index],
          )
        )
          commit(list);
      });
      list.addEventListener("dragend", () => {
        if (!dragging) return;
        if (!dropped) original.forEach((row) => source.appendChild(row));
        dragging.classList.remove("wcyk-dragging");
        dragging = null;
        source = null;
        original = [];
      });
      list.addEventListener("keydown", (e) => {
        if (
          !e.target.closest(".wcyk-field-handle") ||
          !["ArrowUp", "ArrowDown"].includes(e.key)
        )
          return;
        e.preventDefault();
        move(
          e.target.closest(".wcyk-field-item"),
          e.key === "ArrowUp" ? -1 : 1,
        );
      });
      list.addEventListener("click", (e) => {
        const up = e.target.closest(".wcyk-field-up"),
          down = e.target.closest(".wcyk-field-down");
        if (up || down)
          move((up || down).closest(".wcyk-field-item"), up ? -1 : 1);
      });
    });
  }
  if (document.readyState === "loading")
    document.addEventListener("DOMContentLoaded", setup);
  else setup();
  document.addEventListener("click", async function (e) {
    const mark = (node) =>
      node
        .closest("form")
        ?.querySelector('input[name="wcyk[suite_edit]"]')
        ?.dispatchEvent(new Event("change", { bubbles: true }));
    const add = e.target.closest(".wcyk-add-row");
    if (add) {
      const p = add.closest(".wcyk-repeater");
      p.querySelector(".wcyk-rows").insertAdjacentHTML(
        "beforeend",
        p
          .querySelector("template")
          .innerHTML.replaceAll("__INDEX__", String(++count)),
      );
      mark(p);
      return;
    }
    const remove = e.target.closest(".wcyk-remove-row");
    if (remove) {
      const panel = remove.closest(".wcyk-repeater");
      remove.closest(".wcyk-row").remove();
      mark(panel);
      return;
    }
    const pick = e.target.closest(".wcyk-pick-logo");
    if (pick && window.wp?.media) {
      const row = pick.closest("[data-carrier]");
      const frame = wp.media({
        title: "Kargo logosu seçin",
        button: { text: "Bu logoyu kullan" },
        library: { type: "image" },
        multiple: false,
      });
      frame.on("select", () => {
        const image = frame.state().get("selection").first().toJSON(),
          input = row.querySelector(".wcyk-logo-id"),
          preview = row.querySelector(".wcyk-logo-preview");
        input.value = String(image.id);
        input.dispatchEvent(new Event("change", { bubbles: true }));
        preview.replaceChildren();
        const img = document.createElement("img");
        img.src = image.sizes?.medium?.url || image.url;
        img.alt = "Logo önizleme";
        preview.appendChild(img);
      });
      frame.open();
      return;
    }
    const clear = e.target.closest(".wcyk-remove-logo");
    if (clear) {
      const row = clear.closest("[data-carrier]"),
        input = row.querySelector(".wcyk-logo-id"),
        preview = row.querySelector(".wcyk-logo-preview");
      input.value = "0";
      input.dispatchEvent(new Event("change", { bubbles: true }));
      preview.replaceChildren();
      if (preview.dataset.defaultLogo) {
        const img = document.createElement("img");
        img.src = preview.dataset.defaultLogo;
        img.alt = "";
        preview.appendChild(img);
      } else preview.textContent = "Logo eklenmedi";
      return;
    }
    const b = e.target.closest(".wcyk-suite-action");
    if (!b) return;
    const root = b.closest(".wcyk-suite"),
      scope = b.closest(".wcyk-provider-tools") || root,
      output = scope.querySelector(".wcyk-suite-result");
    if (
      b.dataset.op === "sms_test" &&
      !window.confirm(
        "Kaydedilmiş Netgsm hesabından bu numaraya ücretli test SMS’i gönderilsin mi?",
      )
    )
      return;
    const data = new FormData();
    data.set("action", "wcyk_suite");
    data.set("nonce", root.dataset.nonce);
    data.set("op", b.dataset.op);
    data.set("phone", scope.querySelector(".wcyk-test-phone")?.value || "");
    b.disabled = true;
    output.textContent = "İşlem sürüyor…";
    if (b.dataset.op === "yurtici_probe") {
      const password = scope.querySelector(".wcyk-probe-password");
      data.set(
        "probe_environment",
        scope.querySelector(".wcyk-probe-environment").value,
      );
      data.set("probe_user", scope.querySelector(".wcyk-probe-user").value);
      data.set("probe_password", password.value);
      password.value = "";
    }
    try {
      const result = await (
        await fetch(root.dataset.url, {
          method: "POST",
          body: data,
          credentials: "same-origin",
        })
      ).json();
      output.textContent = result.data?.message || "İşlem tamamlanamadı.";
    } catch (e) {
      output.textContent =
        "Yanıt alınamadı; SMS testini tekrarlamadan sağlayıcı kaydını kontrol edin.";
    } finally {
      b.disabled = false;
    }
  });
})();
