<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f4eff4">
    <script>
        // Light or dark before anything draws (resources/js/theme.js keeps it up to date).
        (function () {
            var saved = null;
            try { saved = localStorage.getItem('nachal.theme'); } catch (e) {}
            var mode = saved === 'light' || saved === 'dark' ? saved
                : (window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
            document.documentElement.dataset.theme = mode;
            if (mode === 'dark') document.querySelector('meta[name="theme-color"]').setAttribute('content', '#151016');
        })();
    </script>
    <meta name="description" content="Nachal church member directory">
    <title>Nachal</title>
    <link rel="manifest" href="/manifest.json">
    <link rel="icon" href="/favicon.png" type="image/png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <meta name="apple-mobile-web-app-title" content="Nachal">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <script>
        // If the app itself can't load (a phone that lost its internet halfway through an update),
        // say what to do instead of showing a blank screen. The styles may be missing too, so they're here.
        window.addEventListener('error', function (event) {
            var el = event.target;
            if (!el || el.tagName !== 'SCRIPT' || !/\/build\//.test(el.src || '') || document.getElementById('cant-load')) return;
            var dark = document.documentElement.dataset.theme === 'dark';
            var box = document.createElement('div');
            box.id = 'cant-load';
            box.setAttribute('role', 'alert');
            box.style.cssText = 'position:fixed;inset:0;display:flex;flex-direction:column;justify-content:center;gap:12px;padding:32px;'
                + 'font:17px/1.5 Sora,system-ui,sans-serif;background:' + (dark ? '#151016;color:#f2ebf5' : '#f4eff4;color:#23162b');
            box.innerHTML = '<strong style="font-size:22px;line-height:1.25">Nachal is finishing an update</strong>'
                + '<span>Connect to the internet, then tap Try again. Everything saved on this phone is still here.</span>'
                + '<button type="button" style="align-self:flex-start;margin-top:8px;min-height:48px;padding:0 24px;border:0;border-radius:999px;'
                + 'font:inherit;font-weight:600;background:' + (dark ? '#d38ae2;color:#151016' : '#7b1288;color:#fff') + '">Try again</button>';
            box.querySelector('button').onclick = function () { location.reload(); };
            document.body.appendChild(box);
        }, true);
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div id="app"></div>
    <noscript>Nachal needs JavaScript turned on.</noscript>
@if ($devServer)
    <script>
        // While `npm run dev` is running, remove the offline copy so code changes show up.
        navigator.serviceWorker && navigator.serviceWorker.getRegistrations().then(function (rs) {
            rs.forEach(function (r) { r.unregister(); });
        });
    </script>
@elseif ($swVersion)
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function () {
                navigator.serviceWorker.register('/sw.js?v={{ $swVersion }}');
            });
        }
    </script>
@endif
</body>
</html>
