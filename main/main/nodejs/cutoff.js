'use strict';

/**
 * Le Chrome que pilote un script de ce dossier ne joint que le site lui-même, sur toute instance.
 *
 * Il ouvre une page du site, mais ce qu'elle cite vient en partie d'une saisie : l'image d'un texte mis en forme
 * peut désigner n'importe quelle adresse en http(s), et le serveur irait la chercher, interne comprise. Le borner
 * au site ne retire rien à un document du produit, dont les gabarits ne chargent que le site et ses médias
 * (relevé du 2026-12-20). Sur une instance coupée, le domaine est exigé : sans lui, le script s'arrête plutôt que
 * de lancer un Chrome sans filtre.
 *
 * Deux barrières, parce qu'aucune ne voit tout. L'interception de Puppeteer nomme chaque refus, mais ne voit que les
 * requêtes de la page qu'on lui donne : un WebSocket, une fenêtre ouverte par la page, un service worker et les requêtes
 * de fond de Chrome lui échappent. Le proxy les arrête : Chrome est lancé vers un proxy qui n'existe pas, dont seuls
 * le domaine du site et ses sous-domaines sont dispensés. `<-loopback>` retire à la boucle locale la dispense que
 * Chrome lui accorde d'office, sans quoi une page atteindrait les services qui n'écoutent que sur la machine.
 *
 * Un proxy ne porte que du TCP : l'UDP d'une connexion WebRTC (STUN, TURN) partirait à côté de lui. Chrome est donc
 * lancé avec la consigne de n'ouvrir en WebRTC que ce qui passe par le proxy, c'est-à-dire rien.
 *
 * Le verrou et le domaine arrivent du lanceur PHP (`--cutOff`, `--domain`), qui les lit sur l'instance : un script ne
 * les devine pas. Preuve : main/main/test/CutOff.t.php.
 */

// Le port 9 de la boucle locale : même si un service y écoutait, la requête ne quitterait pas la machine.
const PROXY = 'http://127.0.0.1:9';

const OPAQUE_PROTOCOLS = ['data:', 'blob:', 'about:'];

/**
 * Le domaine auquel le Chrome est borné, celui que le lanceur PHP donne toujours. NULL seulement hors de tout lanceur
 * et hors instance coupée, le cas du témoin de CutOff.t.php, qui prouve que son écoute entend ce qu'un Chrome sans
 * filtre joindrait. Un verrou sans domaine ne borne rien : le script s'arrête plutôt que de lancer Chrome.
 */
const getDomain = (argv) => {

	if(typeof argv.domain === 'string' && argv.domain !== '') {
		return argv.domain.toLowerCase();
	}

	if(argv.cutOff === 1) {
		console.error('cutOff: --cutOff=1 needs --domain, given by the PHP launcher');
		process.exit(1);
	}

	return null;

};

/**
 * Les hôtes admis en plus du site, que le lanceur PHP nomme par `--hosts` sur la dev seulement : la page d'un PDF de
 * dev y cite le logo de la structure sur les médias de production (`main\PdfUi::getLogo()`). Jamais sur une instance
 * coupée, dont le Chrome ne joint que son site.
 */
const getHosts = (argv) => {

	if(argv.cutOff === 1 || typeof argv.hosts !== 'string' || argv.hosts === '') {
		return [];
	}

	return argv.hosts.toLowerCase().split(',');

};

const getLaunchArguments = (domain, hosts = []) => {

	if(domain === null) {
		return [];
	}

	return [
		'--proxy-server=' + PROXY,
		'--proxy-bypass-list=' + ['<-loopback>', domain, '*.' + domain, ...hosts].join(';'),
		'--webrtc-ip-handling-policy=disable_non_proxied_udp',
	];

};

/**
 * Ce qu'une adresse refusée laisse au journal : son protocole et son hôte. Jamais le chemin ni les paramètres,
 * où voyage une signature.
 */
const getRefusal = (address, domain, hosts) => {

	let parsed;

	try {
		parsed = new URL(address);
	} catch(error) {
		return 'unreadable address';
	}

	if(OPAQUE_PROTOCOLS.includes(parsed.protocol)) {
		return null;
	}

	const hostname = parsed.hostname.toLowerCase();

	if(hostname !== '' && (hostname === domain || hostname.endsWith('.' + domain) || hosts.includes(hostname))) {
		return null;
	}

	return parsed.protocol + '//' + hostname;

};

/**
 * À appeler avant page.goto(). `isAdmitted` porte la règle propre au script, qui s'ajoute au verrou et ne le remplace
 * pas : une page n'accepte qu'un jeu d'écouteurs qui décident d'une requête.
 */
const filter = async (page, domain, isAdmitted = null, hosts = []) => {

	if(domain === null && isAdmitted === null) {
		return;
	}

	await page.setRequestInterception(true);

	page.on('request', request => {

		const refusal = (domain !== null) ? getRefusal(request.url(), domain, hosts) : null;

		if(refusal !== null) {
			console.error('cutOff: refused ' + refusal);
			request.abort('blockedbyclient');
		} else if(isAdmitted !== null && isAdmitted(request) === false) {
			request.abort('aborted');
		} else {
			request.continue();
		}

	});

};

/**
 * Ce qu'un script écrit d'une erreur. Sur une instance coupée, chaque adresse y est réduite à son protocole et à son
 * hôte : Puppeteer cite en entier l'adresse d'une navigation refusée, signature comprise, et la sortie du script
 * finit dans une exception du lanceur.
 */
const getFailure = (error, domain) => {

	const message = String((error && error.message) || error);

	if(domain === null) {
		return message;
	}

	// L'adresse court jusqu'au premier blanc : Chrome n'encode ni une parenthèse ni une apostrophe dans un chemin
	return message.replace(/[a-z][a-z0-9+.-]*:\/\/\S*/gi, address => {

		try {
			const parsed = new URL(address);
			return parsed.protocol + '//' + parsed.hostname;
		} catch(error) {
			return 'unreadable address';
		}

	});

};

module.exports = {getDomain, getHosts, getLaunchArguments, filter, getFailure};
