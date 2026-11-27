<?php
/** @var array $_ */
/** @var \OCP\IL10N $l */
?>
<div id="healthbridge-admin" class="section healthbridge">
	<h2><?php p($l->t('Health data')); ?></h2>
	<p class="settings-hint">
		<?php p($l->t('Each instance registers its own developer application with each manufacturer. This keeps the exchange strictly between your server and the manufacturer.')); ?>
	</p>
	<p class="healthbridge-message" role="status" hidden></p>

	<?php foreach ($_['providers'] as $provider): ?>
		<form class="healthbridge-provider-form" data-url="<?php p($provider['saveUrl']); ?>">
			<h3><?php p($provider['name']); ?></h3>
			<?php if ($provider['gateway']): ?>
				<p class="settings-hint">
					<?php p($l->t('%s offers no official access for individuals. Health Bridge reaches it through a small gateway that you run next to Nextcloud (see the garmin-gateway folder). The gateway must not be reachable from the Internet.', [$provider['name']])); ?>
				</p>
				<p>
					<label for="hb-<?php p($provider['id']); ?>-id"><?php p($l->t('Gateway address')); ?></label><br>
					<input type="text" id="hb-<?php p($provider['id']); ?>-id" name="clientId"
						   value="<?php p($provider['clientId']); ?>" placeholder="http://healthbridge-garmin:8765" autocomplete="off">
				</p>
				<p>
					<label for="hb-<?php p($provider['id']); ?>-secret"><?php p($l->t('Gateway secret')); ?></label><br>
					<input type="password" id="hb-<?php p($provider['id']); ?>-secret" name="clientSecret"
						   placeholder="<?php p($provider['hasSecret'] ? $l->t('Stored. Leave empty to keep it.') : ''); ?>"
						   autocomplete="new-password">
				</p>
			<?php else: ?>
				<p class="settings-hint">
					<?php p($l->t('Callback address to declare at the manufacturer:')); ?>
					<br><code><?php p($provider['callbackUrl']); ?></code>
				</p>
				<p>
					<label for="hb-<?php p($provider['id']); ?>-id"><?php p($l->t('Client ID')); ?></label><br>
					<input type="text" id="hb-<?php p($provider['id']); ?>-id" name="clientId"
						   value="<?php p($provider['clientId']); ?>" autocomplete="off">
				</p>
				<p>
					<label for="hb-<?php p($provider['id']); ?>-secret"><?php p($l->t('Client secret')); ?></label><br>
					<input type="password" id="hb-<?php p($provider['id']); ?>-secret" name="clientSecret"
						   placeholder="<?php p($provider['hasSecret'] ? $l->t('Stored. Leave empty to keep it.') : ''); ?>"
						   autocomplete="new-password">
				</p>
			<?php endif; ?>
			<button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
		</form>
	<?php endforeach; ?>

	<template id="healthbridge-strings"
			  data-done="<?php p($l->t('Done.')); ?>"
			  data-failed="<?php p($l->t('The operation failed.')); ?>"
			  data-gateway-ok="<?php p($l->t('Saved. The gateway answers.')); ?>"
			  data-gateway-refused="<?php p($l->t('Saved, but the gateway refuses this secret.')); ?>"
			  data-gateway-unreachable="<?php p($l->t('Saved, but the gateway does not answer at this address.')); ?>"></template>
</div>
