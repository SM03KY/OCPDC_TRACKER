// Printable report page: wire the Print button without an inline handler, which the page's
// Content-Security-Policy refuses. Same-origin script, so 'self' covers it.
const printButton = document.getElementById("reportPrint");
if (printButton) {
    printButton.addEventListener("click", () => window.print());
}
