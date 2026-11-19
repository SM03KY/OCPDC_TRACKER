// Sign-in page behaviour. Extracted from login.php so the page can carry a
// Content-Security-Policy that does not allow inline scripts.

const form = document.getElementById("loginForm");
const errorMessage = document.getElementById("loginError");
const button = document.getElementById("submitButton");

document.getElementById("togglePassword").addEventListener("click", (event) => {
  const password = document.getElementById("password");
  password.type = password.type === "password" ? "text" : "password";
  event.currentTarget.setAttribute("aria-label", password.type === "password" ? "Show password" : "Hide password");
});

form.addEventListener("submit", async (event) => {
  event.preventDefault();
  errorMessage.classList.add("hidden");
  button.disabled = true;
  button.textContent = "Signing in...";
  try {
    const response = await fetch("api.php?action=login", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ username: form.username.value, password: form.password.value })
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(result.error || "Could not sign in.");
    window.location.href = "app.php";
  } catch (error) {
    errorMessage.textContent = error.message;
    errorMessage.classList.remove("hidden");
    button.disabled = false;
    button.textContent = "Sign in";
  }
});
