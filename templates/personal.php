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
					<?php elseif ($provider['status'] === 'paused'): ?>
						<?php p($l->t('On hold: you signed in to the app of %s, which ended the session kept here. Health Bridge signs in again by itself tonight. It will sign the app out.', [$provider['name']])); ?>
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
						<?php if ($provider['keepsPassword']): ?>
							<?php p($l->t('%s offers no official access for individuals. Health Bridge signs in the way the app of the manufacturer does, with your e-mail and your password. This access is unofficial: it may stop working without notice.', [$provider['name']])); ?>
							<br>
							<?php p($l->t('%s accepts one device at a time: each time Health Bridge signs in, the app is signed out on your tablet or phone, and you sign in to it again before your next measure. To spare you, Health Bridge only signs in again at night, or when you click "Synchronize now".', [$provider['name']])); ?>
							<br>
							<?php p($l->t('For that, your password is kept on this server, encrypted. Use a password that serves for nothing else.')); ?>
						<?php else: ?>
							<?php p($l->t('%s offers no official access for individuals. Health Bridge signs in the way the app of the manufacturer does, with your e-mail and your password. They are used once and never stored; only the session is kept, encrypted. This access is unofficial: it may stop working without notice.', [$provider['name']])); ?>
						<?php endif; ?>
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

	<h3><?php p($l->t('Import a file')); ?></h3>
	<p class="settings-hint">
		<?php p($l->t('For what cannot be fetched from a manufacturer. Three kinds of files are read: the export of the Apple Health app (export.zip), the CSV file of the Renpho app and the database of the Gadgetbridge app.')); ?>
		<?php p($l->t('The file is read on your server, then erased. Only the measures are kept.')); ?>
	</p>
	<?php
	$sourceNames = [];
	foreach ($_['import']['sources'] as $id => $name) {
		$sourceNames[$id] = $l->t($name);
	}
	?>
	<form class="healthbridge-import" novalidate
		  data-start-url="<?php p($_['import']['startUrl']); ?>"
		  data-chunk-url="<?php p($_['import']['chunkUrl']); ?>"
		  data-finish-url="<?php p($_['import']['finishUrl']); ?>"
		  data-status-url="<?php p($_['import']['statusUrl']); ?>"
		  data-status="<?php p(json_encode($_['import']['status'])); ?>"
		  data-sources="<?php p(json_encode($sourceNames)); ?>">
		<p>
			<label for="hb-import-file"><?php p($l->t('File to import')); ?></label><br>
			<input type="file" id="hb-import-file" name="file" accept=".zip,.xml,.csv,.db,.sqlite,application/zip,text/csv,text/xml">
		</p>
		<p>
			<input type="checkbox" class="checkbox" id="hb-import-skip" name="skip" checked>
			<label for="hb-import-skip"><?php p($l->t('Apple Health: leave out what Withings and Garmin wrote into it (already read at the source)')); ?></label>
		</p>
		<button type="submit" class="primary"><?php p($l->t('Import')); ?></button>
		<p class="healthbridge-import-state" role="status" hidden></p>
	</form>
	<h3><?php p($l->t('Follow a Gadgetbridge file')); ?></h3>
	<p class="settings-hint">
		<?php p($l->t('Gadgetbridge is a free app for Android that reads watches and bands without the service of their maker. In its settings, turn on the automatic export of its database, into a folder that your phone sends to your Nextcloud files. Then give here the place of that file, or of its folder.')); ?>
		<?php p($l->t('The file is read again each time it changes: the first time for the whole history, then for what is new. It stays in your files and nothing is written into it. Only the measures and the workouts are copied.')); ?>
	</p>
	<?php
	$gb = $_['gadgetbridge'];
	$gbErrors = [
		'missing' => $l->t('No Gadgetbridge file was found at this place.'),
		'no_sqlite' => $l->t('This server cannot open this kind of file: the SQLite module of PHP is missing. Ask your administrator.'),
		'unknown_format' => $l->t('This file is not a database of Gadgetbridge.'),
		'unreadable' => $l->t('The file could not be read. It will be tried again when it changes.'),
		'too_large' => $l->t('The file is too large.'),
		'empty' => $l->t('No measure that can be used was found in this file.'),
	];
	?>
	<form class="healthbridge-import healthbridge-gadgetbridge" novalidate
		  data-save-url="<?php p($gb['saveUrl']); ?>"
		  data-check-url="<?php p($gb['checkUrl']); ?>">
		<p>
			<label for="hb-gadgetbridge-path"><?php p($l->t('Place in your files')); ?></label><br>
			<input type="text" id="hb-gadgetbridge-path" name="path" value="<?php p($gb['path']); ?>"
				   placeholder="Gadgetbridge/Gadgetbridge.db" autocomplete="off" spellcheck="false">
		</p>
		<button type="button" class="healthbridge-gadgetbridge-pick" hidden
				data-title="<?php p($l->t('Gadgetbridge file, or its folder')); ?>"><?php p($l->t('Choose in my files')); ?></button>
		<button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
		<?php if ($gb['path'] !== ''): ?>
			<button type="button" class="healthbridge-gadgetbridge-check"><?php p($l->t('Read now')); ?></button>
			<button type="button" class="healthbridge-gadgetbridge-stop"><?php p($l->t('Stop following')); ?></button>
		<?php endif; ?>
		<p class="healthbridge-import-state healthbridge-gadgetbridge-note" role="alert" hidden></p>
		<?php if (!$gb['available']): ?>
			<p class="healthbridge-import-state" role="status"><?php p($gbErrors['no_sqlite']); ?></p>
		<?php elseif ($gb['state']['status'] === 'waiting'): ?>
			<p class="healthbridge-import-state" role="status"><?php p($l->t('The file will be read within a few minutes. Reload this page to see the result.')); ?>
				<?php if (($gb['state']['time'] ?? 0) > 0): ?>
					<?php p($l->t('Asked at %s.', [$l->l('time', $gb['state']['time'])])); ?>
				<?php endif; ?>
			</p>
		<?php elseif ($gb['state']['status'] === 'done'): ?>
			<p class="healthbridge-import-state" role="status">
				<?php p($l->t('Last reading: %1$s. Measures added or corrected: %2$s. Workouts: %3$s.', [$l->l('datetime', $gb['state']['time'] ?? 0), (string)($gb['state']['added'] ?? 0), (string)($gb['state']['workouts'] ?? 0)])); ?>
				<?php if ($gb['state']['partial'] ?? false): ?>
					<?php p($l->t('The file was damaged: only its beginning was read.')); ?>
				<?php endif; ?>
			</p>
		<?php elseif ($gb['state']['status'] === 'failed'): ?>
			<p class="healthbridge-import-state" role="status"><?php p($gbErrors[$gb['state']['error'] ?? ''] ?? $l->t('The import failed.')); ?></p>
		<?php endif; ?>
	</form>
	<?php foreach ($_['imported'] as $source): ?>
		<div class="healthbridge-provider">
			<strong><?php p($l->t($source['name'])); ?></strong>
			<span class="healthbridge-state"><?php p($l->t('Imported measures: %s', [(string)$source['count']])); ?></span>
			<button class="healthbridge-import-delete"
					data-url="<?php p($source['deleteUrl']); ?>"
					data-confirm="<?php p($l->t('Delete the measures imported from %s? This cannot be undone.', [$l->t($source['name'])])); ?>">
				<?php p($l->t('Delete these measures')); ?>
			</button>
		</div>
	<?php endforeach; ?>

	<?php
	$links = $_['links'];
	$nameOf = static fn (array $source): string => $source['translate'] ? $l->t($source['name']) : $source['name'];
	?>
	<?php if (count($links['sources']) > 1 || count($links['linked']) > 0): ?>
		<h3><?php p($l->t('Show two sources as one')); ?></h3>
		<p class="settings-hint">
			<?php p($l->t('When one source takes over from another, for example a new app for the same watch, both can be drawn as one line on the charts.')); ?>
			<?php p($l->t('On a day that both measured, the first source is kept. Nothing changes in what is stored, nor in the exports.')); ?>
		</p>
		<?php foreach ($links['linked'] as $link): ?>
			<div class="healthbridge-provider">
				<strong><?php p(implode(' + ', array_map($nameOf, $link['sources']))); ?></strong>
				<span class="healthbridge-state"><?php p($l->t('Shown as one line.')); ?></span>
				<button class="healthbridge-link-delete" data-url="<?php p($link['deleteUrl']); ?>"><?php p($l->t('Separate')); ?></button>
			</div>
		<?php endforeach; ?>
		<?php if (count($links['sources']) > 1): ?>
			<form class="healthbridge-import healthbridge-link" novalidate data-save-url="<?php p($links['saveUrl']); ?>">
				<p>
					<label for="hb-link-first"><?php p($l->t('First source')); ?></label>
					<select id="hb-link-first" name="first">
						<?php foreach ($links['sources'] as $source): ?>
							<option value="<?php p($source['id']); ?>"><?php p($nameOf($source)); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="hb-link-second"><?php p($l->t('Source that takes over')); ?></label>
					<select id="hb-link-second" name="second">
						<?php foreach (array_reverse($links['sources']) as $source): ?>
							<option value="<?php p($source['id']); ?>"><?php p($nameOf($source)); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<button type="submit" class="primary"><?php p($l->t('Show as one')); ?></button>
				<p class="healthbridge-import-state healthbridge-link-note" role="alert" hidden><?php p($l->t('Choose two different sources.')); ?></p>
			</form>
		<?php endif; ?>
	<?php endif; ?>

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
	<p class="settings-hint">
		<?php p($l->t('An assistant that speaks MCP (Model Context Protocol) can read your measures through this address, with an app password too. It can read everything and change nothing. What it reads is sent to the company that runs the assistant.')); ?>
		<br><code><?php p($_['mcpUrl']); ?></code>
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
			  data-signin-error="<?php p($l->t('Sign-in failed.')); ?>"
			  data-import-no-file="<?php p($l->t('Choose a file first.')); ?>"
			  data-import-sending="<?php p($l->t('Sending the file: %s', ['{percent} %'])); ?>"
			  data-import-reading="<?php p($l->t('The file is received. It is being read in the background, which can take several minutes. You can leave this page.')); ?>"
			  data-import-since="<?php p($l->t('Reading started at %s.', ['{time}'])); ?>"
			  data-import-done="<?php p($l->t('Last import: %1$s, %2$s. Measures added or corrected: %3$s. Workouts: %4$s.', ['{source}', '{date}', '{added}', '{workouts}'])); ?>"
			  data-import-partial="<?php p($l->t('The file was damaged: only its beginning was read.')); ?>"
			  data-import-error-unknown_format="<?php p($l->t('This file is not an export of Apple Health, a CSV file of Renpho or a database of Gadgetbridge.')); ?>"
			  data-import-error-unreadable="<?php p($l->t('The file could not be read. Make the export again, then send it again.')); ?>"
			  data-import-error-too_large="<?php p($l->t('The file is too large.')); ?>"
			  data-import-error-no_sqlite="<?php p($l->t('This server cannot open this kind of file: the SQLite module of PHP is missing. Ask your administrator.')); ?>"
			  data-gadgetbridge-missing="<?php p($l->t('No Gadgetbridge file was found at this place.')); ?>"
			  data-import-error-empty="<?php p($l->t('No measure that can be used was found in this file.')); ?>"
			  data-import-error-interrupted="<?php p($l->t('The import was interrupted. Please send the file again.')); ?>"
			  data-import-error-error="<?php p($l->t('The import failed.')); ?>"></template>
</div>
