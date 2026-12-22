<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
$periodLabels = [
	30 => $l->t('30 days'),
	90 => $l->t('90 days'),
	365 => $l->t('1 year'),
	0 => $l->t('Everything'),
];
$trendLabels = [
	0 => $l->t('None'),
	1 => $l->t('Light'),
	2 => $l->t('Medium'),
	3 => $l->t('Strong'),
];
?>
<div id="app-content">
	<div id="healthbridge-charts" class="healthbridge-charts"
		 data-series-url="<?php p($_['seriesUrl']); ?>"
		 data-import-status-url="<?php p($_['importStatusUrl']); ?>">
		<header class="hb-header">
			<h2><?php p($l->t('Health data')); ?></h2>
			<div class="hb-filters" role="group" aria-label="<?php p($l->t('Period')); ?>">
				<?php foreach ($_['periods'] as $days): ?>
					<button type="button" class="hb-period" data-days="<?php p((string)$days); ?>" aria-pressed="false">
						<?php p($periodLabels[$days] ?? (string)$days); ?>
					</button>
				<?php endforeach; ?>
			</div>
			<div class="hb-filters" role="group" aria-label="<?php p($l->t('Trend')); ?>"
				 title="<?php p($l->t('Smooths the ups and downs of single days to show the direction. Light and medium: each point is the average of the days around it. Strong: the underlying curve only.')); ?>">
				<span class="hb-filter-label"><?php p($l->t('Trend')); ?></span>
				<?php foreach ($_['trends'] as $level): ?>
					<button type="button" class="hb-trend" data-level="<?php p((string)$level); ?>" aria-pressed="false">
						<?php p($trendLabels[$level] ?? (string)$level); ?>
					</button>
				<?php endforeach; ?>
			</div>
			<div class="hb-sources" role="group" aria-label="<?php p($l->t('Sources shown')); ?>" hidden></div>
		</header>

		<p class="hb-import" role="status" hidden></p>
		<p class="hb-message" role="status" hidden></p>
		<p class="hb-empty" hidden>
			<?php p($l->t('No measure over this period.')); ?>
			<a href="<?php p($_['settingsUrl']); ?>"><?php p($l->t('Connect a source or check the synchronization')); ?></a>
		</p>
		<div class="hb-sections" aria-live="polite"></div>

		<section class="hb-workouts" hidden>
			<h3 class="hb-section-title"><?php p($l->t('Workouts')); ?></h3>
			<div class="hb-workouts-scroll">
				<table class="hb-table hb-workouts-table">
					<thead>
						<tr>
							<th><?php p($l->t('Date')); ?></th>
							<th><?php p($l->t('Sport')); ?></th>
							<th><?php p($l->t('Name')); ?></th>
							<th class="hb-number"><?php p($l->t('Duration')); ?></th>
							<th class="hb-number"><?php p($l->t('Distance')); ?></th>
							<th class="hb-number"><?php p($l->t('Average heart rate')); ?></th>
							<th class="hb-number"><?php p($l->t('Calories')); ?></th>
						</tr>
					</thead>
					<tbody></tbody>
				</table>
			</div>
		</section>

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
				  data-kilometres="<?php p($l->t('%s km', ['{value}'])); ?>"
				  data-beats="<?php p($l->t('%s bpm', ['{value}'])); ?>"
				  data-kilocalories="<?php p($l->t('%s kcal', ['{value}'])); ?>"
				  data-import-reading="<?php p($l->t('A file you sent is being read since %s. The new measures will appear on this page by themselves.', ['{time}'])); ?>"
				  data-import-done="<?php p($l->t('Import finished (%1$s). Measures added or corrected: %2$s.', ['{date}', '{added}'])); ?>"
				  data-import-failed="<?php p($l->t('The import of %s failed. The settings give the reason, under "Import a file".', ['{date}'])); ?>"
				  data-others="<?php p($l->t('Other measures (%s)', ['{count}'])); ?>"
				  data-trend-over="<?php p($l->t('trend, average over %s days', ['{days}'])); ?>"
				  data-trend-strong="<?php p($l->t('underlying trend')); ?>"
				  data-trend-latest="<?php p($l->t('Trend on %s', ['{date}'])); ?>"
				  data-trend-change="<?php p($l->t('%1$s since %2$s', ['{change}', '{date}'])); ?>"
				  data-trend-stable="<?php p($l->t('Stable since %s', ['{date}'])); ?>"
				  data-chart-of="<?php p($l->t('Chart: %s. Use the left and right arrow keys to read the values.', ['{title}'])); ?>"></template>
	</div>
</div>
