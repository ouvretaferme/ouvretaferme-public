<?php
/**
 * La page de saisie d'un réseau : ses fermes renseignent leurs prix sans compte.
 *
 * Publique, en trois étapes, sous le bandeau du réseau. Contrairement au tunnel de
 * `/releves-de-prix/contribuer`, **elle écrit en base** : ce qui est saisi ici
 * appartient au réseau et non à une ferme qui n'existe pas encore, il y a donc bien
 * quelqu'un à qui rattacher les prix dès la deuxième étape franchie.
 *
 * Trois portes d'entrée, qui servent les mêmes écrans. Le lien d'une collecte, que le
 * réseau diffuse comme il veut ; le lien personnel d'une invitation, qui ramène
 * toujours sur la même réponse et reprend ses prix ; et le lien de retour d'une
 * réponse, donné à la fin de la saisie.
 *
 * Sur le lien de la collecte, le compte qui administre une ferme ne répond pas sans compte : la
 * grille porte les prix en cours de sa ferme, et l'envoi les enregistre sur elle comme sa page de
 * prix, en la faisant entrer dans le réseau au besoin (`CollectLib::getStructuresResponse()`).
 *
 * Rien ne se saisit hors d'une collecte ouverte (décidé le 13/10/2026) : l'adresse du réseau
 * seule ne fait que conduire à sa collecte ouverte, et chacune des trois portes rend un bloc
 * vide à la place du formulaire quand il n'y en a pas, ou quand celle du lien est terminée.
 *
 * ⚠️ Les deux jetons ont leur route et ne se devinent pas d'un segment commun : un
 * identifiant d'invitation et un de réponse se ressemblent trait pour trait, et les
 * chercher tour à tour ferait dépendre le résultat de l'ordre des essais.
 */

// Le jeton de retour d'une réponse la rouvre sans compte. Le journal des erreurs reconnait un jeton à sa forme, mais plus
// quand le lien a perdu un caractère à la recopie : son nom le cache encore dans les paramètres, pas dans l'adresse
\dev\ErrorPhpLib::hideParameter('response');

/**
 * Un lien mort mène à une vraie page 404 et non à une erreur : celui qui clique est un
 * producteur avec un lien périmé dans un message, pas quelqu'un qui force une URL.
 * Forme reprise de la boutique publique (`shop/page/public.p.php:94`), le seul autre
 * écran du produit qu'on atteint sans compte par un identifiant.
 */
function responseAiNotFound($data): ViewAction {

	$action = new ViewAction($data, '/error:404');
	$action->setStatusCode(404);

	return $action;

}

/**
 * Le message qui prend la place du formulaire d'une ferme une fois ses `$prices` enregistrés.
 */
function responseAnswered($data, int $prices): ViewAction {

	$data->pricesSent = $prices;
	$data->sent = \quotation\ResponseLib::getSent($data->eStructureProducer);
	$data->answeredAt = ($prices > 0) ? \Clock::datetime() : NULL;
	$data->contributor = \quotation\SubmissionLib::isContributor($data->eStructureProducer);

	return new ViewAction($data, ':/reseau/{fqn}/releves-de-prix:doPrices');

}

/**
 * L'adresse actuelle de la page demandée, construite par les générateurs sur le groupe résolu et jamais
 * relue dans le chemin demandé, avec la requête d'origine.
 */
function responseAiUrl($data): string {

	if($data->eInvitation->notEmpty()) {
		$url = \quotation\ResponseUi::urlInvitation($data->eCommunity, $data->token);
	} else if($data->eResponse->notEmpty()) {
		$url = \quotation\ResponseUi::urlResponse($data->eCommunity, $data->eResponse['token']);
	} else if($data->eCollectNamed->notEmpty()) {
		$url = \quotation\ResponseUi::urlCollect($data->eCommunity, $data->eCollectNamed);
	} else {
		$url = \quotation\ResponseUi::urlCommunity($data->eCommunity);
	}

	// Les paramètres de route sont fusionnés dans $_GET (`framework/core/Page.php`) : seuls les autres voyagent.
	$exclude = ['fqn', 'community', 'invitation', 'response', 'hash'];

	// Sur son propre lien la collecte est dans le chemin : la redire en paramètre ferait deux noms pour une adresse.
	if($data->eInvitation->empty() and $data->eResponse->empty()) {
		$exclude[] = 'collect';
	}

	$query = array_diff_key($_GET, array_flip($exclude));

	if($query !== []) {
		$url .= '?'.http_build_query($query);
	}

	return $url;

}

new Page(function($data) {

		// L'adresse du réseau, ou son id sur les trois anciennes routes de `www`, qui ne font plus que
		// rediriger. Une adresse ancienne désigne encore le groupe (`CommunityRedirect`).
		if(get_exists('fqn')) {

			$data->eCommunity = \structure\CommunityLib::getByAddress(GET('fqn'));
			$data->eStructureCommunity = \structure\StructureLib::getById($data->eCommunity->empty() ? NULL : $data->eCommunity['structure']['id']);

		} else {

			$data->eStructureCommunity = \structure\StructureLib::getById(GET('community', '?int'));
			$data->eCommunity = $data->eStructureCommunity->empty() ? new \structure\Community() : \structure\CommunityLib::getByStructure($data->eStructureCommunity);

		}

		// Le type et non le statut, comme sur l'écran d'administration du groupe : un
		// groupe qui n'a pas le droit de tenir des relevés n'a pas cette page du tout.
		// Éteints, ses relevés la ferment aussi : laisser saisir des prix que rien ne
		// lira serait pire qu'une page absente.
		if(
			$data->eStructureCommunity->empty() or
			$data->eStructureCommunity->acceptGroupQuotationSetting() === FALSE
		) {
			throw responseAiNotFound($data);
		}

		if($data->eStructureCommunity->acceptGroupQuotation() === FALSE) {

			// La grille était à l'écran quand le réseau a éteint ses relevés : l'envoi des prix, le seul à
			// en poster, le dit. Il nomme la collecte dont il vient, sans quoi n'importe quel envoi
			// apprendrait que ce réseau a tenu des relevés.
			if(
				post_exists('price') and
				\quotation\CollectLib::getByReference($data->eStructureCommunity, POST('collect', '?string'))->notEmpty()
			) {
				throw new FailAction('quotation\Response::disabled');
			}

			throw responseAiNotFound($data);

		}

		// Posé sur la structure, `community()` le rend sans requête aux Lib qui écrivent les liens.
		$data->eStructureCommunity['community'] = $data->eCommunity;

		$data->eInvitation = new \quotation\Invitation();
		$data->eResponse = new \quotation\Response();
		$data->token = '';

		$invitation = get_exists('invitation') ? GET('invitation') : POST('invitation', '?string');
		$response = get_exists('response') ? GET('response') : POST('response', '?string');

		if($invitation !== NULL and $invitation !== '') {

			$data->eInvitation = \quotation\InvitationLib::getByToken($invitation);

			if($data->eInvitation->empty() or $data->eInvitation['community']['id'] !== $data->eStructureCommunity['id']) {
				throw responseAiNotFound($data);
			}

			$data->token = $invitation;
			$data->eResponse = \quotation\ResponseLib::getByInvitation($data->eInvitation);

		} else if($response !== NULL and $response !== '') {

			$data->eResponse = \quotation\ResponseLib::getByToken($response);

			if($data->eResponse->empty() or $data->eResponse['community']['id'] !== $data->eStructureCommunity['id']) {
				throw responseAiNotFound($data);
			}

		}

		// La collecte que l'adresse ou le formulaire nomme, puis celle dont la page rend la grille :
		// la collecte nommée si elle est ouverte, sinon, pour un lien qui n'en nomme aucune, la
		// collecte ouverte qui vise la réponse. Une collecte nommée et terminée ne retombe sur
		// aucune autre : la ferme lirait le nom et la date d'une collecte qu'on ne lui a pas adressée.
		if(get_exists('hash')) {
			$reference = GET('hash');
		} else if(get_exists('collect')) {
			$reference = GET('collect');
		} else {
			$reference = POST('collect', '?string');
		}

		$data->eCollectNamed = \quotation\CollectLib::getByReference($data->eStructureCommunity, $reference);

		if(get_exists('hash') and $data->eCollectNamed->empty()) {
			throw responseAiNotFound($data);
		}

		if($data->eCollectNamed->empty()) {
			$data->eCollect = \quotation\CollectLib::getForResponse($data->eStructureCommunity, $data->eResponse);
		} else if($data->eCollectNamed->acceptResponse()) {
			$data->eCollect = $data->eCollectNamed;
		} else {
			$data->eCollect = new \quotation\Collect();
		}

		$data->collectClosed = ($data->eCollectNamed->notEmpty() and $data->eCollect->empty());

		$isCollectLink = ($data->eInvitation->empty() and $data->eResponse->empty());

		// Une ancienne adresse se redirige vers l'adresse actuelle : un réseau renommé, ou le lien d'une
		// collecte écrit `?collect=` avant que le hash n'entre dans le chemin. En GET seulement : un
		// navigateur rejoue un 301 en GET et perdrait ce qui était posté, un POST est donc traité sur
		// le groupe trouvé.
		if(
			\Route::getRequestMethod() === 'GET' and
			get_exists('fqn') and (
				GET('fqn') !== $data->eCommunity['fqn'] or
				($isCollectLink and get_exists('hash') === FALSE and $data->eCollectNamed->notEmpty())
			)
		) {
			throw new PermanentRedirectAction(responseAiUrl($data));
		}

		// L'adresse du réseau seule n'ouvre aucun formulaire : elle conduit à la collecte ouverte
		// s'il y en a une. En 302, la collecte ouverte d'aujourd'hui n'étant pas celle de demain.
		if(
			\Route::getRequestMethod() === 'GET' and
			get_exists('fqn') and
			$isCollectLink and
			$data->eCollectNamed->empty() and
			$data->eCollect->notEmpty()
		) {
			$data->eCollectNamed = $data->eCollect;
			throw new RedirectAction(responseAiUrl($data), httpStatus: 'HTTP/1.1 302 Found');
		}

		// La collecte que nomment les liens d'une étape à l'autre : celle du lien quand il en nomme une,
		// même terminée, pour qu'un retour arrière après la clôture mène à son bloc « terminé » et non à
		// la grille d'une autre collecte ouverte qui viserait la réponse.
		$data->eCollectLink = $data->eCollectNamed->empty() ? $data->eCollect : $data->eCollectNamed;

		$data->step = GET('step', '?string');
		// Ce que l'écran « Envoyé » dit d'une réponse sans compte, posé par la redirection de l'envoi.
		$data->sent = GET('sent', [\quotation\ResponseLib::SENT_NEW, \quotation\ResponseLib::SENT_CORRECTED], \quotation\ResponseLib::SENT_NEW);
		// L'appareil qui a déjà répondu revient par le jeton qu'il a retenu : `device` demande
		// l'écran de reconnaissance, qui nomme la ferme avant de rouvrir ses prix. `restart` est
		// le geste inverse, « Recommencer de zéro », et c'est le JS qui l'exécute au réveil.
		$data->fromDevice = (GET('origin') === 'device');
		$data->forgetDevice = (GET('origin') === 'restart');

		// Le compte d'une ferme saisit pour elle, et jamais pour une réponse sans compte, qui la
		// compterait une seconde fois : ni celui qui n'en est pas administrateur, ni celui dont la
		// collecte ne demande pas la ferme n'ont de formulaire. Sur le lien de la collecte seulement,
		// un lien personnel nommant déjà la réponse qu'il rouvre.
		[
			'cStructureResponse' => $data->cStructureResponse,
			'cStructureMember' => $data->cStructureMember,
			'cStructureOutside' => $data->cStructureOutside,
			'eStructureProducer' => $data->eStructureProducer,
			'isStructureClosed' => $data->isStructureClosed,
			'cQuotation' => $data->cQuotation,
			'prices' => $data->prices,
			'pricesRequired' => $data->pricesRequired,
			'pending' => $data->pending,
			'missing' => $data->missing,
			'cProductionOpening' => $data->cProductionOpening,
		] = \quotation\ResponseLib::getScreen(
			$data->eStructureCommunity,
			\user\ConnectionLib::getOnline(),
			$isCollectLink ? $data->eCollect : new \quotation\Collect(),
			\quotation\CollectLib::getForWrite(\Route::getRequestMethod() === 'POST', $data->eCollectNamed, $data->eCollect),
			$data->eResponse,
			post_exists('structure') ? POST('structure', '?int') : GET('structure', '?int')
		);

		// La tête de la page nomme la collecte du lien et dit la réponse que la personne y a donnée.
		$data->answeredAt = \quotation\ResponseLib::getAnsweredAt($data->eCollectLink, $data->eStructureProducer, $data->eResponse, $data->prices);

		// Pourquoi une collecte ouverte n'a aucun prix à demander.
		if($data->eCollect->notEmpty()) {
			\quotation\ResponseLib::fillMissing($data->eStructureCommunity, $data->eCollect);
		}

		// Un `structure\Structure` jetable et non un `Response` : ce sont les describers du
		// module structure qui décrivent un nom, un pays et un code postal, et la page d'un
		// réseau pose les mêmes questions que le tunnel public, le SIRET en moins.
		// L'identité ne se demande qu'à une réponse neuve, le formulaire part donc vide.
		$data->eStructureForm = \quotation\ContributeLib::getStructure([]);

		// L'adresse de l'étape 2 part vide, ou avec celle du compte connecté. Qui est
		// connecté ne voit ni l'encart « Vous avez déjà un compte ? », ni la carte qui propose
		// d'en créer un une fois les prix envoyés.
		$data->eResponseForm = new \quotation\Response();
		$data->isLogged = \user\ConnectionLib::isLogged();

		if($data->isLogged) {
			$data->eResponseForm['email'] = \user\ConnectionLib::getOnline()['email'];
		}

		// Les fermes qui peuvent rejoindre le réseau avant de répondre. L'action `doJoin` relit
		// cette même liste, et c'est sa seule garde : elle crée le lien d'invitation du réseau
		// sans le droit de le gérer, donc un POST forgé ne doit rien obtenir que la carte n'aurait
		// pas proposé. Pas sur un lien personnel, qui répond déjà au nom d'une ferme connue, ni avec
		// des prix en attente, que l'adhésion laisserait sans réponse à qui les rattacher, ni hors
		// d'une collecte ouverte, où il n'y a rien à quoi répondre, ni pour qui saisit déjà au nom d'une
		// ferme rattachée.
		$data->cStructureJoin = new \Collection();

		if(
			$data->isLogged and
			$data->eStructureProducer->empty() and
			$data->eCollect->notEmpty() and
			$data->eInvitation->empty() and
			$data->eResponse->empty() and
			$data->pending === 0 and
			$data->eStructureCommunity->isMember() === FALSE and
			array_key_exists('member', $data->eStructureCommunity->getAudienceRoles())
		) {
			$data->cStructureJoin = \structure\StructureLib::getShareableByUser(\user\ConnectionLib::getOnline(), $data->eStructureCommunity);
		}

		// « Répondre sans rejoindre » ne vaut que pour la grille : `urlStep()` ne reconduit pas
		// `rejoindre`, mais la carte ne s'affiche jamais ailleurs, et l'étape suivante a des prix
		// en attente qui l'écartent d'elles-mêmes.
		$data->showJoin = ($data->cStructureJoin->notEmpty() and GET('rejoindre') !== 'non');

	})
	->get([
		'/reseau/{fqn}/releves-de-prix',
		'/reseau/{fqn}/releves-de-prix/{hash}',
		'/reseau/{fqn}/releves-de-prix/invitation/{invitation}',
		'/reseau/{fqn}/releves-de-prix/reponse/{response}',
	], function($data) {

		throw new ViewAction($data);

	})
	// Les anciennes adresses par id, sur `www` : la page d'init les a déjà redirigées.
	->get([
		'/releves-de-prix/reseau/{community}',
		'/releves-de-prix/reseau/{community}/invitation/{invitation}',
		'/releves-de-prix/reseau/{community}/reponse/{response}',
	], function($data) {
		throw new PermanentRedirectAction(responseAiUrl($data));
	})
	->post('/reseau/{fqn}/releves-de-prix:doPrices', function($data) {

		$fw = new \FailWatch();

		\quotation\CollectLib::checkResponse($data->eCollectNamed);

		$fw->validate();

		// Une réponse déjà connue écrit tout de suite : son identité est acquise, et lui
		// redemander son nom contredirait le lien personnel, qui la nomme. Le geste tient
		// alors en un seul, « Confirmer mes prix ».
		if($data->eResponse->notEmpty()) {

			$fw = new \FailWatch();

			\quotation\ResponseLib::checkPrices($data->eCommunity, $data->cQuotation, TRUE, $_POST);

			$fw->validate();

			$sent = ($data->answeredAt === NULL) ? \quotation\ResponseLib::SENT_NEW : \quotation\ResponseLib::SENT_CORRECTED;

			$prices = \quotation\ResponseLib::updatePrices($data->eResponse, $data->eCollectNamed, $data->cQuotation, $_POST);

			\quotation\ResponseLib::sendConfirmation($data->eStructureCommunity, $data->eResponse, $data->eCollectNamed, $prices);

			throw new RedirectAction(\quotation\ResponseUi::urlStep($data->eCommunity, '', $data->eResponse['token'], 'done', $data->eCollectLink).'&sent='.$sent);

		}

		\quotation\ResponseLib::checkStructurePosted($data->eStructureProducer, $_POST);

		// La grille d'une ferme s'enregistre sur elle, en un geste comme sur sa page, sauf quand il lui reste quelque chose à dire.
		if($data->eStructureProducer->notEmpty()) {

			$prices = \quotation\ResponseLib::answerGrid($data->eStructureCommunity, \user\ConnectionLib::getOnline(), $data->eCollect, $data->eStructureProducer, $data->cQuotation, $_POST);

			throw ($prices === NULL) ?
				new RedirectAction(\quotation\ResponseUi::urlStep($data->eCommunity, '', '', 'structure', $data->eCollectLink, $data->eStructureProducer)) :
				responseAnswered($data, $prices);

		}

		// Le formulaire d'une réponse sans compte était à l'écran avant que ce compte se connecte dans un autre onglet
		if($data->isStructureClosed) {
			throw new FailAction('quotation\Response::structureChanged');
		}

		$fw = new \FailWatch();

		\quotation\ResponseLib::checkPrices($data->eCommunity, $data->cQuotation, FALSE, $_POST);

		$fw->validate();

		\quotation\ResponseLib::setPending($data->eStructureCommunity, $data->cQuotation, $_POST);

		// La redirection nomme l'étape suivante plutôt que de rejouer `REQUEST_URI` : un
		// `ReloadAction` reconduirait le `?step=` d'un retour en arrière et réafficherait
		// l'écran à l'identique, sans erreur ni indice.
		throw new RedirectAction(\quotation\ResponseUi::urlStep($data->eCommunity, $data->token, '', 'structure', $data->eCollectLink));

	})
	/**
	 * « Rejoindre et répondre » : la ferme passe par l'écran d'adhésion du réseau, qui recueille
	 * ses autorisations et son accord aux règles, puis répond depuis la page de sa ferme.
	 *
	 * Le lien d'invitation du réseau se crée ici s'il manque, et la clé ne sort que par la
	 * redirection : la page publique ne la porte jamais, sans quoi qui la lit pourrait la diffuser.
	 */
	->post('/reseau/{fqn}/releves-de-prix:doJoin', function($data) {

		// La collecte nommée par le bouton, comme pour les deux autres écritures : sans elle, la garde
		// retomberait sur la collecte ouverte du réseau, que le bouton n'a peut-être pas affichée.
		if(
			$data->eCollectNamed->empty() or
			$data->cStructureJoin->empty()
		) {
			throw new NotExpectedAction('Aucune ferme ne peut rejoindre ce réseau depuis cette page');
		}

		$fw = new \FailWatch();

		$eInvite = \structure\InviteLib::createLinkByStructure($data->eStructureCommunity);

		$fw->validate();

		throw new RedirectAction($eInvite->getLink().'&origin=quotation');

	})
	->post('/reseau/{fqn}/releves-de-prix:doStructure', function($data) {

		// ⚠️ Une réponse qui existe déjà ne repasse pas par ici : son identité est écrite,
		// et la créer une seconde fois lèverait sur sa clé primaire. Le cas n'est pas un
		// POST forgé : un retour arrière sur « Votre ferme » après l'envoi, sur un lien
		// personnel, y mène.
		if($data->eResponse->notEmpty()) {
			throw new RedirectAction(\quotation\ResponseUi::urlStep($data->eCommunity, '', $data->eResponse['token'], 'done', $data->eCollectLink));
		}

		// La ferme ne passe ici que pour ce qui lui manque. Sinon ses prix s'écrivent depuis sa grille, où des
		// prix tapés avant la connexion attendent encore. Sans ferme pour laquelle répondre, le compte y lit
		// pourquoi.
		if($data->eStructureProducer->notEmpty() or $data->isStructureClosed) {

			$url = \quotation\ResponseUi::urlStep($data->eCommunity, '', '', 'prices', $data->eCollectLink, $data->eStructureProducer);

			if(
				$data->eStructureProducer->empty() or
				$data->eStructureProducer['missing'] === [] or
				$data->pending === 0
			) {
				throw new RedirectAction($url);
			}

			\quotation\ResponseLib::checkStructurePosted($data->eStructureProducer, $_POST);

			$fw = new \FailWatch();

			\quotation\CollectLib::checkResponse($data->eCollectNamed);

			$fw->validate();

			$prices = \quotation\ResponseLib::answerMissing($data->eStructureCommunity, \user\ConnectionLib::getOnline(), $data->eCollect, $data->eStructureProducer, $data->cQuotation, $_POST);

			throw ($prices === NULL) ? new RedirectAction($url) : responseAnswered($data, $prices);

		}

		// Sans prix en attente, rien à rattacher : c'est le même retour arrière sur le lien
		// ouvert, qui n'a pas de jeton pour retrouver la réponse et en créerait une seconde,
		// vide. On renvoie à la grille.
		if($data->pending === 0) {
			throw new RedirectAction(\quotation\ResponseUi::urlStep($data->eCommunity, $data->token, '', 'prices', $data->eCollectLink));
		}

		$fw = new \FailWatch();

		\quotation\CollectLib::checkResponse($data->eCollectNamed);

		$fw->validate();

		$data->eResponse['community'] = $data->eStructureCommunity;

		if($data->eInvitation->notEmpty()) {
			$data->eResponse['invitation'] = $data->eInvitation;
		}

		// Un second envoi parti avant que celui-ci ait vidé la session lit encore les mêmes
		// prix : il n'en a plus à rattacher, comme le retour arrière du dessus.
		if(\quotation\ResponseLib::answerPending($data->eStructureCommunity, $data->eResponse, $data->eCollectNamed, $data->cQuotation, $_POST) === FALSE) {
			throw new RedirectAction(\quotation\ResponseUi::urlStep($data->eCommunity, $data->token, '', 'prices', $data->eCollectLink));
		}

		if($data->eInvitation->notEmpty()) {
			\quotation\InvitationLib::markResponded($data->eInvitation);
		}

		throw new RedirectAction(\quotation\ResponseUi::urlStep($data->eCommunity, '', $data->eResponse['token'], 'done', $data->eCollectLink).'&sent='.\quotation\ResponseLib::SENT_NEW);

	});
?>
