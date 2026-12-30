'use strict';

/**
 * Recopie dans les `static/lib/` du dépôt les fichiers que le navigateur charge, tirés des paquets npm de ce dossier,
 * avec la licence de chaque paquet. Les fichiers recopiés restent suivis par git : le site les sert sans npm.
 *
 * Mettre à jour une bibliothèque : changer sa version dans package.json, `npm install --save-exact --ignore-scripts`,
 * puis `npm run copy`. La version entre dans le nom du fichier servi ; les appels qui le nomment
 * (`\Asset::lib()`, `SoftwareLib::ASSETS`) changent avec elle, et le fichier de l'ancienne version se retire à la main.
 *
 * Les compléments de three importent `three` et leurs voisins par leur nom de paquet : la copie réécrit ces imports
 * vers le fichier servi du même dossier, comme le veut `LoaderSentinel` (base/scene/test/LoaderSentinel.t.php).
 *
 * Copie modifiée, que ce script ne touche pas : `framework/util/static/lib/bootstrap-icons-1.13.1.svg`, le sprite de
 * bootstrap-icons 1.13.1 (https://github.com/twbs/icons, licence MIT), qui reçoit les glyphes propres au produit
 * (producer, producer-fill, greenhouse, cash-register, mix, currency-euro-circle). Il s'édite à la main et garde son nom.
 *
 * Lancement : `npm run copy`, dans ce dossier.
 */

const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '../../..');
const MODULES = path.join(__dirname, 'node_modules');

// Paquet, fichier dans le paquet, fichier servi depuis la racine du dépôt ({version} : celle du paquet installé).
const FILES = [
	['three', 'build/three.module.min.js', 'base/scene/static/lib/three-{version}.module.min.js'],
	['three', 'examples/jsm/utils/BufferGeometryUtils.js', 'base/scene/static/lib/three-{version}.BufferGeometryUtils.js'],
	['three', 'examples/jsm/renderers/CSS2DRenderer.js', 'base/scene/static/lib/three-{version}.CSS2DRenderer.js'],
	['three', 'examples/jsm/controls/MapControls.js', 'base/scene/static/lib/three-{version}.MapControls.js'],
	['three', 'examples/jsm/controls/OrbitControls.js', 'base/scene/static/lib/three-{version}.OrbitControls.js'],
	['three', 'LICENSE', 'base/scene/static/lib/three-{version}.LICENSE'],
	['chart.js', 'dist/chart.umd.min.js', 'main/main/static/lib/chart-{version}.umd.min.js'],
	['chart.js', 'LICENSE.md', 'main/main/static/lib/chart-{version}.LICENSE'],
	['@turf/turf', 'turf.min.js', 'production/map/static/lib/turf-{version}.min.js'],
	['@turf/turf', 'LICENSE', 'production/map/static/lib/turf-{version}.LICENSE'],
	['sortablejs', 'Sortable.js', 'framework/util/static/lib/Sortable-{version}.js'],
	['sortablejs', 'LICENSE', 'framework/util/static/lib/Sortable-{version}.LICENSE'],
];

const declared = require('./package.json').dependencies;

// Chaque import statique (`import … from`, `export … from`, `import '…'`) vise `three` ou un voisin `./<Nom>.js` que
// la copie sert dans le même dossier, et se réécrit vers son fichier servi. Toute autre cible, et tout import
// dynamique, arrête la copie : le navigateur ne résoudrait pas l'adresse.
function rewriteThreeImports(content, version, source, served) {

	if(/\bimport\s*\(/.test(content)) {
		throw new Error(source + ' porte un import dynamique, que la copie ne sait pas réécrire');
	}

	return content.replace(/(\b(?:from|import)\s*)(['"])([^'"]*)\2/g, (match, keyword, quote, specifier) => {

		const sibling = specifier.match(/^\.\/([A-Za-z0-9]+)\.js$/);
		const name = specifier === 'three' ? 'module.min' : (sibling === null ? null : sibling[1]);
		const target = 'three-' + version + '.' + name + '.js';

		if(name === null || served.has(target) === false) {
			throw new Error(source + ' importe ' + specifier + ', qui ne vise aucun fichier servi dans le même dossier');
		}

		return keyword + quote + './' + target + quote;

	});

}

const getVersion = name => require(path.join(MODULES, name, 'package.json')).version;

const servedThree = new Set(FILES.filter(([name]) => name === 'three').map(([name, file, target]) => path.basename(target.replace('{version}', getVersion(name)))));

for(const [name, file, target] of FILES) {

	const version = getVersion(name);

	if(declared[name] !== version) {
		throw new Error(name + ' ' + version + ' installé, ' + declared[name] + ' demandé par package.json : relancer npm install');
	}

	const source = path.join(MODULES, name, file);
	const destination = path.join(ROOT, target.replace('{version}', version));

	let content = fs.readFileSync(source);

	if(name === 'three' && file.startsWith('examples/')) {
		content = rewriteThreeImports(content.toString('utf8'), version, name + '/' + file, servedThree);
	}

	fs.writeFileSync(destination, content);

	console.log(name + '/' + file + ' -> ' + path.relative(ROOT, destination));

}
