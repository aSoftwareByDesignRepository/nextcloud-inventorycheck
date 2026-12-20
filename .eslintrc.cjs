/* eslint-env node */
/**
 * ESLint for InventoryCheck vanilla browser JS (no bundler).
 * The one non-negotiable rule is no-undef: an undeclared identifier inside a
 * promise callback throws a ReferenceError that the loader's own .catch
 * repaints as "Could not load this page" (locations list, 2026-12-19).
 * Run: npm run lint
 */
module.exports = {
	root: true,
	env: {
		browser: true,
		es2022: true,
	},
	globals: {
		OC: 'readonly',
		OCA: 'readonly',
		t: 'readonly',
		n: 'readonly',
		// CommonJS export guards (`typeof module !== 'undefined'`) make the
		// same files loadable by node tests; the browser never defines it.
		module: 'readonly',
	},
	parserOptions: {
		ecmaVersion: 'latest',
		sourceType: 'script',
	},
	ignorePatterns: ['node_modules/', 'vendor/', 'build/', 'dist/'],
	rules: {
		'no-undef': 'error',
	},
};
