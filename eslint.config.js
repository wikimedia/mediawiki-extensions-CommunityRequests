'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );

// Directories with their own config, which other configs don't apply to.
// These were directories with `"root": true` in .eslintrc.json.
const rootDirs = {
	modules: [ 'modules/**' ],
	tests: [ 'tests/jest/**' ],
	selenium: [ 'tests/selenium/**' ]
};

module.exports = defineConfig( [
	globalIgnores( [
		// Build
		'vendor/',
		'coverage/',

		// Language files written automatically by TranslateWiki
		'**/i18n/**/*.json',
		'!**/i18n/**/en.json',
		'!**/i18n/**/qqq.json'
	] ),

	// jest.config.js, etc.
	{
		ignores: Object.values( rootDirs ).flat(),
		extends: [ wikimedia( 'server' ) ]
	},

	// Code which runs in MediaWiki
	{
		files: rootDirs.modules,
		extends: [ wikimedia( 'client', 'jquery', 'mediawiki' ) ],
		languageOptions: {
			globals: {
				ve: 'readonly'
			}
		},
		rules: {
			'jsdoc/check-alignment': 'error'
		}
	},

	// Jest tests
	{
		files: rootDirs.tests,
		extends: [ wikimedia( 'client/common', 'language/es2020', 'jquery', 'mediawiki', 'jest' ) ],
		languageOptions: {
			globals: {
				global: 'writable',
				mockMwConfigGet: 'writable'
			}
		},
		rules: {
			'compat/compat': [ 'error', 'last 2 chrome versions, last 2 firefox versions' ],
			'max-len': 'off'
		}
	},

	// Selenium tests
	{
		files: rootDirs.selenium,
		extends: [ wikimedia( 'selenium' ) ],
		languageOptions: {
			ecmaVersion: 2022,
			sourceType: 'module',
			globals: {
				mw: 'readonly'
			}
		},
		rules: {
			'wdio/no-pause': 'warn'
		}
	}
] );
