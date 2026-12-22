<?php

declare(strict_types=1);

/**
 * This template is for rendering error messages (not exceptions)
 *
 * @var string $message
 * @var string|null $title
 */
?>

<?php if (isset($title) === true) : ?>
    <h1>
        <?= e($title) ?>
    </h1>
<?php endif; ?>

<p>
    <?= e($message) ?>
</p>