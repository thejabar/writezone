<h1 class="page-title">
    Edit question
</h1>

<?php /* WZ-AZ-08 / T-16: the form behind the previously dangling edit route.
         The service re-checks authorship and the open state on submission;
         this form is the interface, not the authority. */ ?>

<form method="POST" action="/questions/<?= (int) $question['id'] ?>">
    <?= csrf_field() ?>

    <label for="question-title">Title</label>
    <input type="text" id="question-title" name="title" required maxlength="200"
           value="<?= htmlspecialchars((string) $question['title']) ?>">

    <label for="question-body">Body</label>
    <textarea id="question-body" name="body" rows="8" required
              maxlength="10000"><?= htmlspecialchars((string) $question['body']) ?></textarea>

    <button type="submit" class="btn-primary">Save changes</button>
</form>