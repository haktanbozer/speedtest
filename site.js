// Applies the panel settings (results/site.php) to the test pages. The last known values are kept in
// localStorage so that a customised site does not flash the default look on every visit.
window.SITE = (function () {
  const KEY = "st_site_v1";
  const env = window.__SPEEDTEST_ENV__ || {};
  let data = {};
  try {
    data = JSON.parse(localStorage.getItem(KEY)) || {};
  } catch (e) {}

  function isHex(color) {
    return /^#[0-9a-f]{6}$/i.test(color);
  }

  function softColor(hex, alpha) {
    const n = parseInt(hex.slice(1), 16);
    return "rgba(" + (n >> 16) + ", " + ((n >> 8) & 255) + ", " + (n & 255) + ", " + alpha + ")";
  }

  function themeRule(selector, hex) {
    return (
      selector + "{--dl:" + hex + ";--dl-end:" + hex + ";--dl-soft:" + softColor(hex, 0.16) +
      ";--bg-glow-1:" + softColor(hex, 0.12) + "}"
    );
  }

  function applyLook() {
    let style = document.getElementById("siteAccent");
    if (!style) {
      style = document.createElement("style");
      style.id = "siteAccent";
      document.head.appendChild(style);
    }
    const accent = data.accent;
    style.textContent =
      accent && isHex(accent.dark) && isHex(accent.light)
        ? themeRule(":root", accent.dark) + themeRule('html[data-theme="light"]', accent.light)
        : "";

    const logo = document.querySelector(".brand-logo-wrap img");
    if (logo) {
      const src = /^results\/logo\.php\?v=[a-f0-9]+$/.test(data.logo || "") ? data.logo : "images/logo.svg";
      if (logo.getAttribute("src") !== src) logo.setAttribute("src", src);
      logo.classList.toggle("custom", src !== "images/logo.svg");
    }
  }

  return {
    title: function () {
      return env.title || data.title || "";
    },
    lang: function () {
      return data.lang === "tr" || data.lang === "en" ? data.lang : "";
    },
    get: function (key) {
      return data[key];
    },
    applyLook: applyLook,
    // Resolves when the settings are known, or after 3 seconds at the latest
    load: function () {
      if (env.telemetry === false) return Promise.resolve(); // no database in this mode
      const request = fetch("results/site.php", { cache: "no-store" })
        .then(function (res) {
          return res.ok ? res.json() : null;
        })
        .then(function (fresh) {
          if (!fresh || fresh.available !== true) return;
          data = fresh;
          try {
            localStorage.setItem(KEY, JSON.stringify(fresh));
          } catch (e) {}
        })
        .catch(function () {});
      const timeout = new Promise(function (resolve) {
        setTimeout(resolve, 3000);
      });
      return Promise.race([request, timeout]);
    }
  };
})();
