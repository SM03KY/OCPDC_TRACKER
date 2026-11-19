<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

// The session cookie is minted on this first start, so the hardened flags are applied here
// through bootstrap.php before anything else can happen.
aip_start_session();
aip_send_security_headers(true);

// Re-reads the account, so a session left behind by a deleted or deactivated user lands on the
// sign-in form instead of bouncing between this page and app.php.
if (aip_load_session_user() !== null) {
    header('Location: app.php');
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign In | OCPDC PPA Tracker</title>
    <link rel="icon" href="images/favicon.ico" sizes="any">
    <link rel="icon" href="images/favicon-32x32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="images/favicon-16x16.png" type="image/png" sizes="16x16">
    <link rel="apple-touch-icon" href="images/apple-touch-icon.png" sizes="180x180">
    <link rel="manifest" href="site.webmanifest">
    <meta name="theme-color" content="#1c2a4a">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="assets/js/tailwind-config.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/ui.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        h1, h2 { font-family: 'Manrope', sans-serif; }
        .ledger-lines { background-image: linear-gradient(to bottom, transparent 31px, rgba(255,255,255,.09) 32px); background-size: 100% 32px; }
    </style>
</head>
<body class="min-h-screen bg-[#f8fafc] text-slate-800 flex items-center justify-center p-5">
    <main class="login-shell w-full max-w-5xl min-h-[580px] grid md:grid-cols-[1fr_1.05fr] bg-white shadow-2xl shadow-slate-900/10 border border-slate-200 rounded-xl overflow-hidden">
        <section class="login-brand-panel ledger-lines relative bg-[#1c2a4a] text-white px-8 py-10 md:px-12 md:py-12 flex flex-col justify-between">
            <div>
                <div class="flex items-center gap-3">
                    <img src="images/logo.png" alt="Official Seal of the City Government of Laoag" class="h-14 w-14 shrink-0 rounded-full border border-white/30 bg-white shadow">
                    <div class="leading-tight">
                        <p class="text-[10px] font-bold uppercase tracking-[.2em] text-brand-200">OCPDC</p>
                        <p class="mt-0.5 text-xl font-extrabold tracking-tight text-white">PPA Tracker</p>
                        <p class="mt-1 text-[11px] text-white/70">City Government of Laoag · Ilocos Norte</p>
                    </div>
                </div>
                <p class="mt-10 text-xs uppercase tracking-[.18em] text-brand-200">Local Government Unit</p>
                <h1 class="mt-3 text-3xl font-extrabold leading-tight">OCPDC   <br>TRACKER</h1>
                <p class="mt-4 max-w-sm text-sm leading-6 text-brand-100/75">A shared register for AIP projects, climate tagging, review, and audit.</p>
            </div>
            <div class="mt-16 border-t border-white/15 pt-5 flex items-center gap-3 text-sm text-brand-100/80">
                <i class="fa-solid fa-shield-halved text-brand-200"></i>
                <span>Role-based access for your office</span>
            </div>
        </section>
        <section class="login-form-panel px-8 py-10 md:px-14 md:py-14 flex flex-col justify-center">
            <p class="text-xs font-bold uppercase tracking-[.16em] text-brand-700">Account sign in</p>
            <h2 class="mt-2 text-2xl font-extrabold text-slate-900">Welcome back</h2>
            <p class="mt-2 text-sm text-slate-500">Use the account assigned to your role.</p>
            <form id="loginForm" class="mt-8 space-y-5">
                <label class="block text-sm font-semibold text-slate-700">Username
                    <span class="relative block mt-1.5"><i class="fa-regular fa-user absolute left-3 top-1/2 -translate-y-1/2 text-slate-400"></i><input id="username" name="username" required autocomplete="username" class="w-full rounded-md border border-slate-300 py-3 pl-10 pr-3 outline-none focus:border-brand-600 focus:ring-2 focus:ring-brand-600/15"></span>
                </label>
                <label class="block text-sm font-semibold text-slate-700">Password
                    <span class="relative block mt-1.5"><i class="fa-solid fa-lock absolute left-3 top-1/2 -translate-y-1/2 text-slate-400"></i><input id="password" name="password" type="password" required autocomplete="current-password" class="w-full rounded-md border border-slate-300 py-3 pl-10 pr-11 outline-none focus:border-brand-600 focus:ring-2 focus:ring-brand-600/15"><button type="button" id="togglePassword" aria-label="Show password" class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700"><i class="fa-regular fa-eye"></i></button></span>
                </label>
                <p id="loginError" role="alert" class="hidden rounded-md border border-red-200 bg-red-50 px-3 py-2.5 text-sm text-red-800"></p>
                <button id="submitButton" class="w-full rounded-md bg-[#1c2a4a] py-3 text-sm font-bold text-white hover:bg-[#16223c] focus:ring-4 focus:ring-brand-600/20">Sign in</button>
            </form>
            <p class="mt-8 text-xs text-slate-400">Contact your system administrator if you need an account.</p>
        </section>
    </main>
    <script type="module" src="assets/js/login.js"></script>
</body>
</html>
