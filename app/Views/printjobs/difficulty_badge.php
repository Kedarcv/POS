<?php
/**
 * For the office only: print operators do not see scores.
 *
 * @var object $job
 * @var bool   $is_print_operator
 */
use App\Libraries\Print_performance;

?>
<?php if (! $is_print_operator && $job->difficulty !== null) { ?><span class="label label-default" title="<?= Print_performance::level((int) $job->difficulty) ?>">Difficulty <?= (int) $job->difficulty ?>/10</span><?php } ?>
