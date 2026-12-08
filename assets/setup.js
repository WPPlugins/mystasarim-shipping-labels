(() => {
  const button = document.getElementById("wcyk-import-tracking");
  if (!button) return;
  const status = document.getElementById("wcyk-import-status");
  const submit = button.form.querySelector('[type="submit"]');
  button.addEventListener("click", async () => {
    button.disabled = submit.disabled = true;
    let scanned = 0;
    let imported = 0;
    let retry = 0;
    let page = 1;
    status.textContent = "Siparişler taranıyor…";
    try {
      do {
        const body = new URLSearchParams({
          action: "wcyk_import_tracking",
          nonce: button.dataset.nonce,
          page,
        });
        const response = await fetch(button.dataset.url, {
          method: "POST",
          body,
          credentials: "same-origin",
        });
        const result = await response.json();
        if (!response.ok || !result.success)
          throw new Error(result.data?.message);
        scanned += result.data.scanned;
        imported += result.data.imported;
        retry += result.data.retry;
        page = result.data.next;
        status.textContent =
          scanned +
          " sipariş tarandı, " +
          imported +
          " takip kaydı kopyalandı.";
      } while (page);
      if (retry)
        status.textContent +=
          " " +
          retry +
          " kayıt yeniden denenmeli. İçe aktarmayı tekrar başlatabilirsiniz.";
    } catch (error) {
      status.textContent =
        error.message ||
        "İçe aktarma tamamlanamadı. Düğmeye yeniden basarak taramayı tekrar çalıştırabilirsiniz.";
    } finally {
      button.disabled = submit.disabled = false;
    }
  });
})();
