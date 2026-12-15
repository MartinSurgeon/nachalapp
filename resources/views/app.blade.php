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
