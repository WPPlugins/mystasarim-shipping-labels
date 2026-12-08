(function ($) {
  "use strict";
  const invoiceFields = [
    "billing_wcyk_tckn",
    "billing_wcyk_tax_office",
    "billing_wcyk_tax_number",
    "billing_company",
  ];
  const identityFields = "#billing_wcyk_tckn,#billing_wcyk_tax_number";
  const normalizeIdentity = (value) => value.replace(/[\s\p{Z}.-]/gu, "");
  function validTckn(value) {
    if (!/^[1-9][0-9]{10}$/.test(value)) return false;
    const digits = Array.from(value, Number);
    const odd = digits[0] + digits[2] + digits[4] + digits[6] + digits[8];
    const even = digits[1] + digits[3] + digits[5] + digits[7];
    return (
      (((odd * 7 - even) % 10) + 10) % 10 === digits[9] &&
      digits.slice(0, 10).reduce((sum, digit) => sum + digit, 0) % 10 ===
        digits[10]
    );
  }
  function validVkn(value) {
    if (!/^[0-9]{10}$/.test(value) || value === "0000000000") return false;
    let sum = 0;
    for (let index = 0; index < 9; index++) {
      const position = 9 - index;
      const digit = (Number(value[index]) + position) % 10;
      if (digit) sum += (digit * 2 ** position) % 9 || 9;
    }
    return (10 - (sum % 10)) % 10 === Number(value[9]);
  }
  function clearIdentityError(input, row) {
    const errorId = input.attr("id") + "_wcyk_format_error";
    row.find(".wcyk-identity-error").remove();
    const describedBy = (input.attr("aria-describedby") || "")
      .split(/\s+/)
      .filter((id) => id && id !== errorId);
    if (describedBy.length)
      input.attr("aria-describedby", describedBy.join(" "));
    else input.removeAttr("aria-describedby");
  }
  function validateIdentity() {
    if (this.disabled) return;
    const input = $(this),
      row = input.closest(".form-row");
    const value = normalizeIdentity(this.value);
    if (this.value !== value) this.value = value;
    const isTaxNumber = this.id === "billing_wcyk_tax_number";
    const valid = validTckn(value) || (isTaxNumber && validVkn(value));
    clearIdentityError(input, row);
    if (!value) {
      const required = row.hasClass("validate-required");
      row
        .removeClass("woocommerce-validated")
        .toggleClass(
          "woocommerce-invalid woocommerce-invalid-required-field",
          required,
        );
      if (required) input.attr("aria-invalid", "true");
      else input.removeAttr("aria-invalid");
      return;
    }
    row
      .removeClass("woocommerce-invalid-required-field")
      .toggleClass("woocommerce-invalid", !valid)
      .toggleClass("woocommerce-validated", valid);
    if (valid) {
      input.removeAttr("aria-invalid");
      return;
    }
    const errorId = this.id + "_wcyk_format_error";
    const message = isTaxNumber
      ? "Geçerli bir vergi numarası girin."
      : "Geçerli bir T.C. kimlik numarası girin.";
    row.append(
      $("<p>", {
        id: errorId,
        class: "checkout-inline-error-message wcyk-identity-error",
        role: "alert",
        text: message,
      }),
    );
    input
      .attr("aria-invalid", "true")
      .attr(
        "aria-describedby",
        [input.attr("aria-describedby"), errorId].filter(Boolean).join(" "),
      );
  }
  $(document).on("blur change validate", identityFields, validateIdentity);
  $(document).on("input", identityFields, function () {
    const value = normalizeIdentity(this.value);
    if (value === this.value) return;
    const caret = normalizeIdentity(
      this.value.slice(0, this.selectionStart),
    ).length;
    this.value = value;
    this.setSelectionRange(caret, caret);
  });
  $(document).on("paste", identityFields, function (event) {
    const pasted = event.originalEvent?.clipboardData?.getData("text");
    if (!pasted || pasted === normalizeIdentity(pasted)) return;
    event.preventDefault();
    this.setRangeText(
      normalizeIdentity(pasted),
      this.selectionStart,
      this.selectionEnd,
      "end",
    );
    $(this).trigger("input");
    validateIdentity.call(this);
  });
  let refreshedAmountRequired;
  function invoice() {
    const type = $("#billing_wcyk_invoice_type").val();
    if (!type) return;
    const marker = $("#wcyk-invoice-limit").attr("data-wcyk-amount-required");
    const amountRequired =
      refreshedAmountRequired ??
      (marker === undefined
        ? window.wcykCheckout?.invoiceRequired
        : marker === "yes");
    const corporate = type === "corporate";
    for (const id of invoiceFields) {
      if (id === "billing_company" && !$("#billing_wcyk_tax_office").length)
        continue;
      const input = $("#" + id),
        row = input.closest(".form-row");
      if (!row.length) continue;
      const personalId = id === "billing_wcyk_tckn";
      const visible = personalId ? !corporate : corporate;
      const required =
        visible &&
        (input.attr("data-wcyk-required") === "yes" ||
          (personalId && !!amountRequired));
      const requirementChanged = row.hasClass("validate-required") !== required;
      row.toggle(visible).toggleClass("validate-required", required);
      input
        .prop("disabled", !visible)
        .prop("required", required)
        .attr("aria-required", String(required));
      if (!visible || requirementChanged) {
        row.removeClass((index, names) =>
          (
            names.match(/\bwoocommerce-(?:invalid[\w-]*|validated)\b/g) || []
          ).join(" "),
        );
        clearIdentityError(input, row);
        row.find(".checkout-inline-error-message").remove();
        input.removeAttr("aria-invalid");
        if (
          input.attr("aria-describedby") === id + "_description" &&
          !document.getElementById(id + "_description")
        ) {
          input.removeAttr("aria-describedby");
        }
      }
      const label = row.find('label[for="' + id + '"]');
      label.find(".required,.optional").remove();
      if (required)
        label.append(
          $("<abbr>", { class: "required", title: "zorunlu", text: "*" }).css(
            "margin-inline-start",
            "0.25em",
          ),
        );
      else if (visible)
        label.append(
          $("<span>", { class: "optional", text: "(isteğe bağlı)" }).css(
            "margin-inline-start",
            "0.25em",
          ),
        );
      if (visible && input.is(identityFields) && input.val())
        validateIdentity.call(input[0]);
    }
  }
  // WooCommerce validates fields after inserting the notices and before firing checkout_error.
  $(document).on(
    "validate",
    ["billing_wcyk_invoice_type", ...invoiceFields]
      .map((id) => "#" + id)
      .join(","),
    function () {
      if (
        !this.disabled &&
        $(this.form).find(
          '.woocommerce-NoticeGroup-checkout [data-id="' + this.id + '"]',
        ).length
      ) {
        $(this)
          .attr("aria-invalid", "true")
          .closest(".form-row")
          .removeClass("woocommerce-validated")
          .addClass("woocommerce-invalid");
      }
    },
  );
  const addressFields = [
    "address_1",
    "address_2",
    "wcyk_neighborhood",
    "country",
  ];
  const deliveryInputs = ["billing", "shipping"]
    .flatMap((part) => addressFields.map((field) => "#" + part + "_" + field))
    .join(",");
  const shownAddressErrors = new WeakMap();
  function updateAddressAttributes() {
    const config = window.wcykCheckout;
    const placeholders = config?.addressPlaceholders;
    if (!placeholders || !document.querySelector("form.checkout")) return;
    for (const part of ["billing", "shipping"]) {
      const line = document.getElementById(part + "_address_1");
      if (!line) continue;
      const country = document.getElementById(part + "_country")?.value;
      if (country === "TR") line.setAttribute("maxlength", config.addressMax);
      else line.removeAttribute("maxlength");
      line.setAttribute(
        "placeholder",
        placeholders[country] ?? placeholders.default,
      );
    }
  }
  function validateDelivery(event) {
    if (!window.wcykCheckout?.deliveryAddress) return;
    const form = document.querySelector("form.checkout");
    if (!form) return;
    const separate = form.querySelector(
      "#ship-to-different-address-checkbox",
    )?.checked;
    const { addressMin, addressMax, addressWarning } = window.wcykCheckout;
    const typing = event?.type === "input";
    const methods = [
      ...form.querySelectorAll(
        'input[name^="shipping_method"]:checked,input[type="hidden"][name^="shipping_method"],select[name^="shipping_method"]',
      ),
    ];
    const pickup =
      methods.length &&
      methods.every((method) =>
        /^(local_pickup|pickup_location)(:|$)/.test(method.value),
      );
    for (const prefix of ["billing", "shipping"]) {
      const [line1, line2, neighborhood, country] = addressFields.map((field) =>
        document.getElementById(prefix + "_" + field),
      );
      const row = line1?.closest(".form-row");
      if (!row) continue;
      const errorId = line1.id + "_wcyk_address_error";
      const existing = document.getElementById(errorId);
      const priorWarning = shownAddressErrors.get(line1);
      const clean = (value) =>
        (value || "")
          .replace(/<[^>]*>|%[a-f\d]{2}/gi, "")
          .replace(/\s+/g, " ")
          .trim();
      let address = clean(line1.value + " " + (line2?.value || ""));
      const area = clean(neighborhood?.value);
      if (area && !address.includes(area))
        address = (area + " " + address).trim();
      const length = Array.from(address).length;
      const active =
        (prefix === "billing" || separate) &&
        !pickup &&
        country?.value === "TR";
      const filled = !!clean(line1.value);
      const invalid =
        active && filled && (length < addressMin || length > addressMax);
      if (typing && !priorWarning) continue;
      const descriptions = (line1.getAttribute("aria-describedby") || "")
        .split(/\s+/)
        .filter((id) => id && id !== errorId);
      if (invalid) {
        shownAddressErrors.set(line1, addressWarning);
        if (existing) existing.textContent = addressWarning;
        else
          row.append(
            $("<p>", {
              id: errorId,
              class: "checkout-inline-error-message wcyk-address-error",
              role: "alert",
              text: addressWarning,
            })[0],
          );
        row.classList.remove("woocommerce-validated");
        row.classList.add("woocommerce-invalid");
        line1.setAttribute("aria-invalid", "true");
        descriptions.push(errorId);
      } else if (existing || priorWarning) {
        existing?.remove();
        shownAddressErrors.delete(line1);
        if (filled) row.classList.remove("woocommerce-invalid-required-field");
        if (!row.classList.contains("woocommerce-invalid-required-field")) {
          row.classList.remove("woocommerce-invalid");
          line1.removeAttribute("aria-invalid");
        }
      }
      if (
        active &&
        filled &&
        !invalid &&
        !row.classList.contains("woocommerce-invalid")
      )
        row.classList.add("woocommerce-validated");
      if (descriptions.length)
        line1.setAttribute("aria-describedby", descriptions.join(" "));
      else line1.removeAttribute("aria-describedby");
    }
  }
  $(document).on("blur change validate", deliveryInputs, validateDelivery);
  $(document).on("input", deliveryInputs, () =>
    setTimeout(() => validateDelivery({ type: "input" }), 0),
  );
  $(document).on(
    "change",
    "#billing_country,#shipping_country",
    updateAddressAttributes,
  );
  $(document).on(
    "change",
    '#ship-to-different-address-checkbox,[name^="shipping_method"]',
    validateDelivery,
  );

  const pending = {},
    areaPending = {},
    selections = {},
    templates = {};
  function destroySelect(field) {
    if (typeof $.fn?.selectWoo === "function" && $(field).data("select2"))
      $(field).selectWoo("destroy");
  }
  function restoreText(id, clear = false) {
    const field = document.getElementById(id);
    if (!field) return;
    if (field.tagName !== "SELECT" || !templates[id]) {
      if (clear) field.value = "";
      return;
    }
    destroySelect(field);
    const input = templates[id].cloneNode();
    input.value = clear ? "" : field.value;
    field.replaceWith(input);
  }
  function renderPlace(field, options, placeholder, value, tags = false) {
    const id = field.id;
    if (field.tagName !== "SELECT") templates[id] = field.cloneNode();
    destroySelect(field);
    const select = document.createElement("select");
    for (const attribute of field.attributes) {
      if (
        ![
          "type",
          "value",
          "class",
          "list",
          "maxlength",
          "data-placeholder",
        ].includes(attribute.name)
      )
        select.setAttribute(attribute.name, attribute.value);
    }
    select.className = "select";
    select.setAttribute("data-placeholder", placeholder);
    if (!select.hasAttribute("aria-label"))
      select.setAttribute("aria-label", tags ? "Mahalle / köy" : "İlçe");
    select.add(new Option(placeholder, ""));
    for (const name of options) select.add(new Option(name, name));
    if (value && !options.includes(value)) select.add(new Option(value, value));
    select.value = value;
    field.replaceWith(select);
    if (typeof $.fn?.selectWoo === "function") {
      $(select).selectWoo({
        width: "100%",
        placeholder,
        allowClear: tags,
        tags,
        createTag: (params) => {
          const term = params.term.trim();
          return tags && term && Array.from(term).length <= 150
            ? { id: term, text: term }
            : null;
        },
      });
    }
  }
  async function load(prefix, clear) {
    if (!window.wcykCheckout?.places) return;
    const country = $("#" + prefix + "_country").val(),
      state = $("#" + prefix + "_state").val(),
      city = $("#" + prefix + "_city");
    const identity = country + "|" + state;
    const reset =
      clear &&
      selections[prefix] !== undefined &&
      selections[prefix] !== identity;
    selections[prefix] = identity;
    const generation = (pending[prefix] || 0) + 1;
    pending[prefix] = generation;
    if (reset || country !== "TR" || !state) {
      areaPending[prefix] = (areaPending[prefix] || 0) + 1;
      restoreText(prefix + "_city", reset);
      restoreText(prefix + "_wcyk_neighborhood", reset);
    }
    if (country !== "TR" || !city.length || !state) return;
    try {
      const u = new URL(wcykCheckout.url, location.href);
      u.search = new URLSearchParams({ action: "wcyk_places", state });
      const r = await (await fetch(u)).json();
      if (pending[prefix] !== generation || !r.success || !r.data.length)
        return;
      const old = document.getElementById(prefix + "_city");
      if (old) renderPlace(old, r.data, "İlçe seçin", old.value);
      await neighborhoods(prefix);
    } catch (e) {
      /* Preserve the text field when local data cannot be loaded. */
    }
  }
  async function neighborhoods(prefix) {
    const state = $("#" + prefix + "_state").val(),
      district = $("#" + prefix + "_city").val();
    const generation = (areaPending[prefix] || 0) + 1;
    areaPending[prefix] = generation;
    if (!district || $("#" + prefix + "_country").val() !== "TR") return;
    try {
      const u = new URL(wcykCheckout.url, location.href);
      u.search = new URLSearchParams({
        action: "wcyk_places",
        state,
        district,
      });
      const r = await (await fetch(u)).json();
      const field = document.getElementById(prefix + "_wcyk_neighborhood");
      if (
        areaPending[prefix] !== generation ||
        !field ||
        !r.success ||
        !r.data.length ||
        typeof $.fn?.selectWoo !== "function"
      )
        return;
      renderPlace(field, r.data, "Mahalle / köy seçin", field.value, true);
    } catch (e) {
      /* Preserve manual neighborhood entry when the list is unavailable. */
    }
  }
  $(document).on("change", "#billing_wcyk_invoice_type", invoice);
  for (const p of ["billing", "shipping"]) {
    $(document).on("change", "#" + p + "_state,#" + p + "_country", () =>
      load(p, true),
    );
    $(document).on("change", "#" + p + "_city", () => {
      restoreText(p + "_wcyk_neighborhood", true);
      neighborhoods(p);
      validateDelivery();
    });
  }
  $(function () {
    invoice();
    updateAddressAttributes();
    validateDelivery();
    for (const p of ["billing", "shipping"]) load(p, false);
  });
  $(document.body).on("updated_checkout", function (event, data) {
    const fragment = data?.fragments?.["#wcyk-invoice-limit"];
    if (fragment)
      refreshedAmountRequired =
        $(fragment).attr("data-wcyk-amount-required") === "yes";
    invoice();
    updateAddressAttributes();
    validateDelivery({ type: "input" });
  });
})(jQuery);
