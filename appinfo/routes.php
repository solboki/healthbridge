<?php

declare(strict_types=1);

return [
	'routes' => [
		// Charts page.
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#series', 'url' => '/series', 'verb' => 'GET'],

		// OAuth2 dance with a provider.
		['name' => 'oauth#connect', 'url' => '/oauth/{provider}/connect', 'verb' => 'GET'],
		['name' => 'oauth#callback', 'url' => '/oauth/{provider}/callback', 'verb' => 'GET'],

		// Sign-in with e-mail and password, for sources without an open API.
		['name' => 'credential#login', 'url' => '/credentials/{provider}/login', 'verb' => 'POST'],
		['name' => 'credential#code', 'url' => '/credentials/{provider}/code', 'verb' => 'POST'],

		// Actions of the personal settings page (session + CSRF token).
		['name' => 'connection#sync', 'url' => '/connections/{provider}/sync', 'verb' => 'POST'],
		['name' => 'connection#disconnect', 'url' => '/connections/{provider}', 'verb' => 'DELETE'],
		['name' => 'connection#purge', 'url' => '/data', 'verb' => 'DELETE'],
		['name' => 'export#download', 'url' => '/export.{format}', 'verb' => 'GET'],

		// Import of a file (Apple Health, Renpho), sent in pieces.
		['name' => 'import#start', 'url' => '/imports', 'verb' => 'POST'],
		['name' => 'import#chunk', 'url' => '/imports/chunk', 'verb' => 'POST'],
		['name' => 'import#finish', 'url' => '/imports/finish', 'verb' => 'POST'],
		['name' => 'import#status', 'url' => '/imports/status', 'verb' => 'GET'],
		['name' => 'import#delete', 'url' => '/imports/{source}', 'verb' => 'DELETE'],

		// The Gadgetbridge file to follow in the files of the user.
		['name' => 'gadgetbridge#save', 'url' => '/gadgetbridge', 'verb' => 'PUT'],
		['name' => 'gadgetbridge#check', 'url' => '/gadgetbridge/check', 'verb' => 'POST'],

		// Sources drawn as one line on the charts page.
		['name' => 'source_link#save', 'url' => '/links', 'verb' => 'POST'],
		['name' => 'source_link#delete', 'url' => '/links/{source}', 'verb' => 'DELETE'],

		// Door for assistants (Model Context Protocol), with an app password.
		['name' => 'mcp#message', 'url' => '/mcp', 'verb' => 'POST'],
		['name' => 'mcp#unsupported', 'url' => '/mcp', 'verb' => 'GET'],
		['name' => 'mcp#unsupported', 'url' => '/mcp', 'verb' => 'DELETE', 'postfix' => 'delete'],

		// Administrator only.
		['name' => 'admin#save', 'url' => '/admin/providers/{provider}', 'verb' => 'PUT'],
	],
	'ocs' => [
		// Read-only API for third-party tools.
		['name' => 'measure_api#index', 'url' => '/api/v1/measures', 'verb' => 'GET'],
		['name' => 'measure_api#workouts', 'url' => '/api/v1/workouts', 'verb' => 'GET'],
		['name' => 'measure_api#types', 'url' => '/api/v1/types', 'verb' => 'GET'],
	],
];
