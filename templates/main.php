<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
$periodLabels = [
	30 => $l->t('30 days'),
	90 => $l->t('90 days'),
	365 => $l->t('1 year'),
	0 => $l->t('Everything'),
];
?>
<div id="app-content">
	<div id="healthbridge-charts" class="healthbridge-charts"
		 data-series-url="<?php p($_['seriesUrl']); ?>">
		<header class="hb-header">
			<h2><?php p($l->t('Health data')); ?></h2>
			<div class="hb-filters" role="group" aria-label="<?php p($l->t('Period')); ?>">
				<?php foreach ($_['periods'] as $days): ?>
					<button type="button" class="hb-period" data-days="<?php p((string)$days); ?>" aria-pressed="false">
						<?php p($periodLabels[$days] ?? (string)$days); ?>
					</button>
				<?php endforeach; ?>
			</div>
		</header>

		<p class="hb-message" role="status" hidden></p>
		<p class="hb-empty" hidden>
			<?php p($l->t('No measure over this period.')); ?>
			<a href="<?php p($_['settingsUrl']); ?>"><?php p($l->t('Connect a source or check the synchronization')); ?></a>
		</p>
		<div class="hb-sections" aria-live="polite"></div>

		<p class="hb-footnote">
			<a href="<?php p($_['settingsUrl']); ?>"><?php p($l->t('Sources, export and deletion')); ?></a>
		</p>

		<?php // Texts used by the script. The braces are placeholders it fills in. ?>
		<template id="healthbridge-chart-strings"
				  data-failed="<?php p($l->t('The data could not be loaded.')); ?>"
				  data-latest="<?php p($l->t('Latest value, %s', ['{date}'])); ?>"
				  data-table="<?php p($l->t('Show as a table')); ?>"
				  data-date="<?php p($l->t('Date')); ?>"
				  data-hours-minutes="<?php p($l->t('%1$s h %2$s min', ['{h}', '{m}'])); ?>"
				  data-minutes="<?php p($l->t('%1$s min', ['{m}'])); ?>"
				  data-hours="<?php p($l->t('%1$s h', ['{h}'])); ?>"
				  data-week-of="<?php p($l->t('Week of %s', ['{date}'])); ?>"
				  data-total-day="<?php p($l->t('per day')); ?>"
				  data-total-week="<?php p($l->t('daily average, by week')); ?>"
				  data-total-month="<?php p($l->t('daily average, by month')); ?>"
				  data-reading-week="<?php p($l->t('weekly average')); ?>"
				  data-chart-of="<?php p($l->t('Chart: %s. Use the left and right arrow keys to read the values.', ['{title}'])); ?>"></template>
	</div>
</div>
