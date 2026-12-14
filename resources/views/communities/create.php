<h1 class="page-title">
    Create a community
</h1>

<?php /* The visibility choices are the two values the service accepts. There is no
         'restricted' community type in WriteZone, and offering one here would put a
         visibility class into the interface that canSee() does not decide. */ ?>

<form method="POST" action="/communities">
    <?= csrf_field() ?>

    <label for="community-name">Name</label>
    <input type="text" id="community-name" name="name" required maxlength="120">

    <label for="community-description">Description</label>
    <textarea id="community-description" name="description" rows="3" maxlength="2000"></textarea>

    <label for="community-topic">Topic (optional)</label>
    <input type="text" id="community-topic" name="topic" maxlength="120">

    <label for="community-visibility">Visibility</label>
    <select id="community-visibility" name="visibility">
        <option value="public">Public — anyone may join</option>
        <option value="private">Private — membership requires approval</option>
    </select>

    <button type="submit" class="btn-primary">Create community</button>
</form>