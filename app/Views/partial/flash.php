<?php
/**
 * The message left by the previous action, if any.
 */
foreach (['message' => 'success', 'error' => 'danger'] as $key => $style) {
    if (session($key)) { ?>
        <div class="alert alert-<?= $style ?>" role="<?= $key === 'error' ? 'alert' : 'status' ?>"><?= esc(session($key)) ?></div>
    <?php }
    }
