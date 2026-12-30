<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

const ALARMMANAGER_TEST_THEMES = [
	// Cacti develop.
	'cacti', 'canvas', 'dark', 'daybreak', 'deepness', 'emerald', 'midwinter', 'modern', 'paper-plane', 'paw', 'raspberry', 'sunrise',
	// Cacti 1.2.x only.
	'classic', 'linklight'
];

const ALARMMANAGER_TEST_THEME_TOKENS = [
	'--search-border', '--search-card', '--search-text', '--search-tint', '--search-muted', '--search-accent', '--search-warn', '--search-danger',
	'--cc-header-bg', '--cc-header-image', '--cc-header-fg',
	'--cc-sev-up', '--cc-sev-warn', '--cc-sev-down',
	'--cc-series-1', '--cc-series-2', '--cc-series-3', '--cc-series-4', '--cc-series-5', '--cc-series-6'
];

describe('Theme stylesheets', function (): void {
	it('define every token for the page and for the maximize dialog', function (string $theme): void {
		$file = dirname(__DIR__, 3) . '/css/' . $theme . '.css';

		expect($file)->toBeFile();

		$css = file_get_contents($file);

		// The block that applies in every colour mode, so a mode override alone does not count.
		expect(preg_match('/^#alarmmanager_app,\n#alarmmanager_dashboard_dialog \{\n(.*?)^\}/ms', $css, $block))->toBe(1);
		preg_match_all('/^\t(--[a-z0-9-]+): [^;]+;$/m', $block[1], $tokens);

		expect(array_diff(ALARMMANAGER_TEST_THEME_TOKENS, $tokens[1]))->toBe([]);
	})->with(ALARMMANAGER_TEST_THEMES);

	it('restyle severity and series colours for the second mode of a theme that has two', function (string $theme, string $mode): void {
		$css = file_get_contents(dirname(__DIR__, 3) . '/css/' . $theme . '.css');

		expect(preg_match("/^html\[data-theme-color='" . $mode . "'\] #alarmmanager_app,\n[^{]*#alarmmanager_dashboard_dialog \{\n(.*?)^\}/ms", $css, $block))->toBe(1);

		foreach (preg_grep('/^--cc-(sev|series)-/', ALARMMANAGER_TEST_THEME_TOKENS) as $token) {
			expect($block[1])->toContain("\t" . $token . ': ');
		}
	})->with([['canvas', 'dark'], ['daybreak', 'dark'], ['linklight', 'dark'], ['midwinter', 'light']]);
});
