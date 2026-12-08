(function () {
  "use strict";
  const api = window.wc?.blocksCheckout || window.wc?.wcBlocksCheckout,
    element = window.wp?.element,
    plugins = window.wp?.plugins,
    data = window.wcykAgreements;
  if (
    !api?.ExperimentalOrderMeta ||
    !element ||
    !plugins ||
    !data?.rows?.length
  )
    return;
  const h = element.createElement;
  function Content() {
    return h(
      "div",
      { className: "wcyk-agreement-previews" },
      data.rows.map((row, i) => {
        const body = [
          h("div", {
            key: "body",
            dangerouslySetInnerHTML: { __html: row.content },
          }),
          h(
            "a",
            {
              key: "link",
              href: row.url,
              target: "_blank",
              rel: "noopener noreferrer",
            },
            "Şablon sayfasını aç",
          ),
        ];
        if (data.display === "modal")
          return h(
            "div",
            { key: i },
            h(
              "button",
              {
                type: "button",
                onClick: () =>
                  document.getElementById("wcyk-block-agree-" + i).showModal(),
              },
              row.title,
            ),
            h(
              "dialog",
              {
                id: "wcyk-block-agree-" + i,
                style: { maxWidth: "80vw", maxHeight: "80vh" },
              },
              h("h3", null, row.title),
              ...body,
              h(
                "button",
                {
                  type: "button",
                  onClick: (e) => e.currentTarget.closest("dialog").close(),
                },
                "Kapat",
              ),
            ),
          );
        return h("details", { key: i }, h("summary", null, row.title), ...body);
      }),
    );
  }
  plugins.registerPlugin("wcyk-agreements", {
    scope: "woocommerce-checkout",
    render: () => h(api.ExperimentalOrderMeta, null, h(Content)),
  });
})();
