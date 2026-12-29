/**
 * Build a disposable WordPress Playground blueprint (no production data).
 * Usage from repo root:
 * node tests/strategy-notification-playground-blueprint.mjs > /tmp/strategy-qa.json
 * mkdir -p /tmp/strategy-qa-output
 * wp-playground-cli run-blueprint --wp=7.2 --php=8.5 \
 *   --blueprint=/tmp/strategy-qa.json --mount-dir /tmp/strategy-qa-output /results
 * Repeat with --wp=7.1. Run only in an isolated environment.
 */
import {readFileSync} from 'node:fs';
const mu='wp-content/mu-plugins/';
const files=['softkom-strategy-request.php','softkom-sales-notifications.php'];
const php=readFileSync('tests/run-strategy-notification-wordpress-qa.php','utf8');
const code=php.replace('<?php',"<?php\ndefine('SOFTKOM_STRATEGY_ISOLATED_QA',true);");
console.log(JSON.stringify({steps:[
 {step:'mkdir',path:'/wordpress/wp-content/mu-plugins'},
 ...files.map(f=>({step:'writeFile',path:'/wordpress/wp-content/mu-plugins/'+f,data:readFileSync(mu+f,'utf8')})),
 {step:'runPHP',code}
]}));
