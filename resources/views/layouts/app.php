<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >
    <title>
        <?= htmlspecialchars($title ?? 'WriteZone') ?>
    </title>
    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css"
        integrity="sha384-nRgPTkuX86pH8yjPJUAFuASXQSSl2/bBUiNV47vSYpKFxHJhbcrGnmlYpYJMeD7a"
        crossorigin="anonymous"
    >
    <link
    rel="stylesheet"
    href="/assets/css/app.css?v=<?= filemtime(BASE_PATH . '/public_html/assets/css/app.css') ?>"
>
</head>
<body>
    <?php require BASE_PATH . '/resources/views/partials/navbar.php'; ?>
    <main class="container">
        <?php if ($message = flash('success')): ?>
            <div class="flash-success" role="status">
                <i class="fa-solid fa-circle-check"></i>
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        <?php if ($message = flash('error')): ?>
            <div class="flash-error" role="alert">
                <i class="fa-solid fa-circle-exclamation"></i>
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        <?php if ($message = flash('warning')): ?>
            <div class="flash-warning" role="status">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        <?php require $view; ?>
    </main>
    <?php require BASE_PATH . '/resources/views/partials/footer.php'; ?>
    <button
    id="theme-toggle"
    type="button"
    class="theme-toggle-fab"
    aria-label="Toggle theme"
>
    <i class="fa-solid fa-moon"></i>
</button>
    <script
    defer
    src="/assets/js/theme.js?v=<?= filemtime(
        BASE_PATH . '/public_html/assets/js/theme.js'
    ) ?>"
></script>
<script
    defer
    src="/assets/js/studio.js?v=<?= filemtime(
        BASE_PATH . '/public_html/assets/js/studio.js'
    ) ?>"
></script>
<script
    defer
    src="/assets/js/comments.js?v=<?= filemtime(
        BASE_PATH . '/public_html/assets/js/comments.js'
    ) ?>"
></script>
<script
    defer
    src="/assets/js/app.js?v=<?= filemtime(
        BASE_PATH . '/public_html/assets/js/app.js'
    ) ?>"
></script>
</body>
</html>