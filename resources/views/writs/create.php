<?php
// WZ-AZ-19 / WP-06: this page emitted its own <!DOCTYPE>/<html>/<head>/<body>
// nested inside layouts/app.php - a double document. It is now a plain view
// fragment like every other page in the application.
?>
<h1>New Writ</h1>

<form method="POST" action="/writs">
    <?= csrf_field() ?>

    <textarea
        name="content"
        rows="6"
        cols="60"
        maxlength="1000"
        placeholder="What's happening?"
        required
    ></textarea>

    <br><br>

    <button type="submit">
        Publish Writ
    </button>

</form>