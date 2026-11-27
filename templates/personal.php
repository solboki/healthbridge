<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
?>
<div id="healthbridge-personal" class="section healthbridge">
	<h2><?php p($l->t('Health data')); ?></h2>
	<p class="settings-hint">
		<?php p($l->t('Your server fetches your measures directly from the manufacturer and keeps a copy here. Nothing goes through a third party.')); ?>
	</p>
	<p class="healthbridge-message" role="status" hidden></p>

	<h3><?php p($l->t('Sources')); ?></h3>
	<?php foreach ($_['providers'] as $provider): ?>
		<?php $signIn = $provider['signInHere'] && $provider['configured'] && (!$provider['connected'] || $provider['status'] === 'reconnect'); ?>
		<div class="healthbridge-provider"
			 data-sync-url="<?php p($provider['syncUrl']); ?>"
			 data-disconnect-url="<?php p($provider['disconnectUrl']); ?>">
			<strong><?php p($provider['name']); ?></strong>
			<?php if (!$provider['configured']): ?>
				<span class="healthbridge-state"><?php p($l->t('Not set up yet. Ask your administrator.')); ?></span>
			<?php elseif ($signIn): ?>
				<span class="healthbridge-state">
					<?php p($provider['connected'] ? $l->t('The session ended. Please sign in again.') : $l->t('Not connected.')); ?>
				</span>
			<?php elseif (!$provider['connected']): ?>
				<a class="button primary" href="<?php p($provider['connectUrl']); ?>"><?php p($l->t('Connect')); ?></a>
			<?php else: ?>
				<span class="healthbridge-state">
					<?php if ($provider['status'] === 'reconnect'): ?>
						<?php p($l->t('Access was withdrawn. Please connect again.')); ?>
					<?php elseif ($provider['lastSync'] > 0): ?>
						<?php p($l->t('Last synchronization: %s', [$l->l('datetime', $provider['lastSync'])])); ?>
					<?php else: ?>
						<?php p($l->t('Connected, first import pending.')); ?>
					<?php endif; ?>
				</span>
				<?php if ($provider['status'] === 'reconnect'): ?>
					<a class="button primary" href="<?php p($provider['connectUrl']); ?>"><?php p($l->t('Connect')); ?></a>
				<?php else: ?>
					<button class="healthbridge-sync"><?php p($l->t('Synchronize now')); ?></button>
				<?php endif; ?>
				<button class="healthbridge-disconnect"><?php p($l->t('Disconnect')); ?></button>
				<?php if ($provider['moreAvailable'] && $provider['status'] !== 'reconnect'): ?>
					<p class="healthbridge-more">
						<?php p($l->t('This version can also fetch your activity and your sleep. Authorize it once at the manufacturer:')); ?>
						<a class="button" href="<?php p($provider['connectUrl']); ?>"><?php p($l->t('Authorize')); ?></a>
					</p>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ($provider['signInHere'] && $provider['connected'] && $provider['status'] === 'reconnect'): ?>
				<button class="healthbridge-disconnect"><?php p($l->t('Disconnect')); ?></button>
			<?php endif; ?>

			<?php if ($signIn): ?>
				<?php // "novalidate": the browser would refuse to send the code while the hidden password field is empty. ?>
				<form class="healthbridge-signin" novalidate
					  data-login-url="<?php p($provider['loginUrl']); ?>"
					  data-code-url="<?php p($provider['codeUrl']); ?>">
					<p class="settings-hint">
						<?php p($l->t('%s offers no official access for individuals. Health Bridge signs in the way the app of the manufacturer does, with your e-mail and your password. They are used once and never stored; only the session is kept, encrypted. This access is unofficial: it may stop working without notice.', [$provider['name']])); ?>
					</p>
					<div class="healthbridge-signin-step" data-step="login">
						<p>
							<label for="hb-<?php p($provider['id']); ?>-email"><?php p($l->t('E-mail of your %s account', [$provider['name']])); ?></label><br>
							<input type="email" id="hb-<?php p($provider['id']); ?>-email" name="email" autocomplete="off">
						</p>
						<p>
							<label for="hb-<?php p($provider['id']); ?>-password"><?php p($l->t('Password')); ?></label><br>
							<input type="password" id="hb-<?php p($provider['id']); ?>-password" name="password" autocomplete="off">
						</p>
						<button type="submit" class="primary"><?php p($l->t('Sign in')); ?></button>
					</div>
					<div class="healthbridge-signin-step" data-step="code" hidden>
						<p>
							<label for="hb-<?php p($provider['id']); ?>-code"><?php p($l->t('Verification code received by e-mail or text message')); ?></label><br>
							<input type="text" id="hb-<?php p($provider['id']); ?>-code" name="code" inputmode="numeric" autocomplete="one-time-code">
						</p>
						<button type="submit" class="primary"><?php p($l->t('Confirm')); ?></button>
					</div>
				</form>
			<?php endif; ?>
		</div>
	<?php endforeach; ?>

	<h3><?php p($l->t('Stored measures')); ?></h3>
	<?php if (count($_['summary']) === 0): ?>
		<p><?php p($l->t('No measure yet.')); ?></p>
	<?php else: ?>
		<p class="settings-hint">
			<?php p($l->t('One line per kind of measure. The values themselves are in the exports below.')); ?>
			<?php p($l->t('Activity is a total per day. Sleep is one value per night, dated at wake-up.')); ?>
		</p>
		<table class="healthbridge-summary">
			<thead>
				<tr>
					<th><?php p($l->t('Measure')); ?></th>
					<th class="healthbridge-number"><?php p($l->t('Number of readings')); ?></th>
					<th class="healthbridge-number"><?php p($l->t('Latest value')); ?></th>
					<th><?php p($l->t('Latest reading')); ?></th>
					<th><?php p($l->t('First reading')); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($_['summary'] as $row): ?>
					<tr>
						<td><?php p($row['knownType'] ? $l->t($row['label']) : $row['label']); ?></td>
						<td class="healthbridge-number"><?php p((string)$row['count']); ?></td>
						<td class="healthbridge-number">
							<?php if ($row['duration'] !== null && $row['duration'][0] > 0): ?>
								<?php p($l->t('%1$s h %2$s min', [(string)$row['duration'][0], str_pad((string)$row['duration'][1], 2, '0', STR_PAD_LEFT)])); ?>
							<?php elseif ($row['duration'] !== null): ?>
								<?php p($l->t('%1$s min', [(string)$row['duration'][1]])); ?>
							<?php else: ?>
								<?php p(trim(\OCA\HealthBridge\Model\MeasureType::formatValue($row['value'], $l->getLocaleCode()) . ' ' . ($row['translateUnit'] ? $l->t($row['displayUnit']) : $row['displayUnit']))); ?>
							<?php endif; ?>
						</td>
						<td><?php p($l->l('date', $row['last'])); ?></td>
						<td><?php p($l->l('date', $row['first'])); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<h3><?php p($l->t('Use your data elsewhere')); ?></h3>
	<p>
		<a class="button" href="<?php p($_['csvUrl']); ?>"><?php p($l->t('Export as CSV')); ?></a>
		<a class="button" href="<?php p($_['jsonUrl']); ?>"><?php p($l->t('Export as JSON')); ?></a>
	</p>
	<p class="settings-hint">
		<?php p($l->t('Other tools can read your measures through this address, with an app password created in the Security section:')); ?>
		<br><code><?php p($_['apiUrl']); ?></code>
	</p>

	<h3><?php p($l->t('Delete')); ?></h3>
	<p>
		<button class="healthbridge-purge error"
				data-url="<?php p($_['purgeUrl']); ?>"
				data-confirm="<?php p($l->t('Delete all measures stored here? This cannot be undone.')); ?>">
			<?php p($l->t('Delete all my measures')); ?>
		</button>
	</p>
	<p class="settings-hint">
		<?php p($l->t('Deleting here does not delete anything at the manufacturer.')); ?>
	</p>

	<template id="healthbridge-strings"
			  data-done="<?php p($l->t('Done.')); ?>"
			  data-failed="<?php p($l->t('The operation failed.')); ?>"
			  data-disconnect="<?php p($l->t('Disconnect this source? Measures already imported are kept.')); ?>"
			  data-connected="<?php p($l->t('Source connected.')); ?>"
			  data-refused="<?php p($l->t('The connection was not completed.')); ?>"
			  data-signin-wait="<?php p($l->t('Signing in. This can take a minute or two, please do not reload the page.')); ?>"
			  data-signin-needs_code="<?php p($l->t('A verification code was sent to you. Enter it below.')); ?>"
			  data-signin-refused="<?php p($l->t('The e-mail, the password or the code was refused.')); ?>"
			  data-signin-blocked="<?php p($l->t('The manufacturer is blocking sign-ins for now. Wait a few hours before trying again.')); ?>"
			  data-signin-expired="<?php p($l->t('The code came too late. Please start again.')); ?>"
			  data-signin-not_configured="<?php p($l->t('The gateway is not set up or does not answer. Ask your administrator.')); ?>"
			  data-signin-error="<?php p($l->t('Sign-in failed.')); ?>"></template>
</div>
