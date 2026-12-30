// Runs before the first paint: a theme chosen by the visitor wins, otherwise the device setting is used
(function () {
  let saved = null;
  try {
    saved = localStorage.getItem("st_theme_v2");
  } catch (e) {}
  const light = saved ? saved === "light" : window.matchMedia("(prefers-color-scheme: light)").matches;
  document.documentElement.setAttribute("data-theme", light ? "light" : "dark");
})();
