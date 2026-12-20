<?php

return [
	'secret' => env('FIGURE_SECRET', ''),

	'transcode' => [
		'max_parallel' => (int) env('FIGURE_TRANSCODE_MAX_PARALLEL', '5'),
		'retry_after' => (int) env('FIGURE_TRANSCODE_RETRY_AFTER', '60'),
	],
];
