// localStorage throws when the visitor blocks site data; the pages must work without it
window.STORE = {
  get: function (key) {
    try {
      return localStorage.getItem(key);
    } catch (e) {
      return null;
    }
  },
  set: function (key, value) {
    try {
      localStorage.setItem(key, value);
    } catch (e) {}
  },
  remove: function (key) {
    try {
      localStorage.removeItem(key);
    } catch (e) {}
  }
};

// Runs before the first paint: a theme chosen by the visitor wins, otherwise the device setting is used
(function () {
  const saved = STORE.get("st_theme_v2");
  const light = saved ? saved === "light" : window.matchMedia("(prefers-color-scheme: light)").matches;
  document.documentElement.setAttribute("data-theme", light ? "light" : "dark");
})();
