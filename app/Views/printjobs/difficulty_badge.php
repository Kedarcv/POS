<?php
/**
 * @var object $job
 */
use App\Libraries\Print_performance;

?>
<?php if ($job->difficulty !== null) { ?><span class="label label-default" title="<?= Print_performance::level((int) $job->difficulty) ?>">Difficulty <?= (int) $job->difficulty ?>/10</span><?php } ?>
