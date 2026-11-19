// Tailwind Play CDN configuration, shared by app.html, login.php and setup.php.
// It lives in a file rather than an inline <script> so the Content-Security-Policy does not
// have to allow inline scripts. Must load after the Tailwind CDN script.
(function () {
  var config = {
    theme: {
      extend: {
        fontFamily: {
          sans: ["Inter", "sans-serif"],
          display: ["Manrope", "sans-serif"]
        },
        colors: {
          // GovPlan Tracker brand palette, carried over from the prototype theme:
          // navy is the primary accent, green stays reserved for success states.
          brand: {
            50: "#f5f7fb",
            100: "#e9eef7",
            200: "#cad5e8",
            300: "#a4b5d6",
            400: "#5b6f9e",
            500: "#33436b",
            600: "#1c2a4a",
            700: "#16223c",
            800: "#111e3b",
            900: "#0b1428"
          }
        }
      }
    }
  };
  if (window.tailwind) {
    window.tailwind.config = config;
  } else {
    window.tailwind = { config: config };
  }
})();
