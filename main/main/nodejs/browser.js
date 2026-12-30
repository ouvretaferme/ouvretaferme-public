'use strict';

/**
 * Lance le Chrome que pilote un script de ce dossier, avec son bac à sable.
 *
 * Le bac à sable enferme le moteur qui lit la page : une page qui exploiterait un défaut de Chrome n'atteint pas les
 * fichiers du serveur. Il demande au système des espaces de noms que tous n'accordent pas (un conteneur Docker sans
 * réglage, un service systemd à `RestrictNamespaces`), et Chrome refuse alors de démarrer. Il est relancé sans, plutôt
 * que de ne rendre aucun document, et UNPROTECTED le dit au lanceur PHP, qui le signale (`ChromeLib::run()`). Un
 * conteneur Docker, celui de la dev, enferme déjà Chrome et ne se signale pas.
 */

const fs = require('fs');

const UNPROTECTED = 'Chrome launched without its sandbox';

const launch = async (puppeteer, options) => {

	try {
		return await puppeteer.launch(options);
	} catch(error) {

		// Seul un Chrome qui démarre sans son bac à sable met celui-ci en cause : toute autre panne se répète ici
		const browser = await puppeteer.launch({...options, args: ['--no-sandbox', ...options.args]});

		if(fs.existsSync('/.dockerenv') === false) {
			console.error(UNPROTECTED);
		}

		return browser;

	}

};

module.exports = {launch};
