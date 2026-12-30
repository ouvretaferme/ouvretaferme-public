<?php
// L'adresse chiffrée d'un lien de désinscription suffit, avec l'ancienne empreinte, à désinscrire la personne : le
// journal des erreurs ne la garde pas
\dev\ErrorPhpLib::hideParameter('input');

new Page(function($data) {

		$data->eStructure = \structure\StructureLib::getById(INPUT('structure'))->validate('canCommunication');

		\structure\StructureLib::connectDatabase($data->eStructure);

	})
	->get('createCollection', fn($data) => throw new ViewAction($data))
	->post('doCreateCollection', function($data) {

		$eContactReference = new \mail\Contact([
			'structure' => $data->eStructure,
			'newsletter' => (bool)POST('newsletter')
		]);

		$cContact = new Collection();

		// Une ligne vide, ou faite d'espaces, n'est pas une adresse
		$emails = preg_split('/\s*\R\s*/', POST('emails'), flags: PREG_SPLIT_NO_EMPTY);

		$fw = new \FailWatch();

		foreach($emails as $email) {

			$eContact = clone $eContactReference;
			$eContact->build(['email'], ['email' => $email], new \PropertyList('create'));


			$cContact[] = $eContact;

		}

		$fw->validate();

		if($cContact->empty()) {
			throw new FailAction('mail\Contact::email.empty');
		}

		$created = \mail\ContactLib::createCollection($cContact);

		if($created === 0) {
			throw new FailAction(($cContact->count() > 1) ? 'mail\Contact::email.duplicateCollection' : 'mail\Contact::email.duplicate');
		}

		throw new RedirectAction(
			$created > 1 ?
				\structure\StructureUi::urlCommunicationsContact($data->eStructure).'?success=mail\\Contact::createdCollection' :
				\structure\StructureUi::urlCommunicationsContact($data->eStructure).'?success=mail\\Contact::created'
		);

	});

new \mail\ContactPage(fn($data) => \structure\StructureLib::connectByIds(\mail\Contact::model(), [INPUT('id')]))
	->read('get', function($data) {

		\mail\ContactLib::fillCustomers($data->e);

		throw new ViewAction($data);

	})
	->doUpdateProperties('doUpdateActive', ['active'], fn($data) => throw new ViewAction($data))
	->doUpdateProperties('doUpdateNewsletter', ['newsletter'], function($data) {

		\mail\ContactLib::fillCustomers($data->e);

		throw new ViewAction($data);

	})
	->doDelete(fn() => throw new ReloadAction());

new Page()
	->get('/optIn/{structure}/{checksum}', function($data) {

		$data->eStructure = \structure\StructureLib::getById(GET('structure'))->validate();

		// Le formulaire renvoie l'empreinte reçue, jamais getChecksum() : la page donnerait celle d'aujourd'hui à qui
		// n'a qu'un ancien lien
		$data->checksum = GET('checksum');
		// Lue sans retirer d'espace : un « + » en tête de l'adresse chiffrée en est un ici (`getByUnsubscribeLink()`)
		$data->input = GET('input', is_string(...));

		// Un e-mail parti avant le 2026-10-21 porte une empreinte qui n'est plus reconnue : son lien ne permet plus que
		// de se désinscrire. Il ne montre pas l'adresse, qu'un lien recopié sur un site donnerait à tous ses visiteurs
		$data->isUnsubscribe = ($data->eStructure->checkChecksum($data->checksum) === FALSE);

		if($data->isUnsubscribe) {

			if(\mail\ContactLib::getByUnsubscribeLink($data->eStructure, $data->checksum, $data->input)->empty()) {
				throw new NotExpectedAction();
			}

			throw new ViewAction($data);

		}

		$data->consent = GET('consent', 'bool', TRUE);

		$data->key = GET('key');
		$data->email = \main\CryptLib::decrypt($data->input, 'mail');

		// Un lien abîmé retombe sur le formulaire du lien générique, où l'adresse se tape
		if($data->email === NULL) {
			$data->input = NULL;
		}

		throw new ViewAction($data);

	})
	->get('export', function($data) {

		$data->eStructure = \structure\StructureLib::getById(GET('id'))->validate('canCommunication');

		\structure\StructureLib::connectDatabase($data->eStructure);

		$data->search = \mail\ContactLib::getSearch($data->eStructure, $_GET);
		$data->search->set('export', TRUE);

		$data->cContact = \mail\ContactLib::getByStructure($data->eStructure, search: $data->search);

		throw new ViewAction($data);

	})
	->post('doUpdateOptInByEmail', function($data) {

		$eStructure = \structure\StructureLib::getById(POST('id'))->validate();
		$data->eStructure = $eStructure;

		$data->consent = POST('consent', 'bool');
		$data->isProven = FALSE;

		// La page publique ne s'ouvre que sur son checksum : le POST le redemande, sinon n'importe qui
		// changerait les abonnements de n'importe quelle structure sans en avoir le lien
		if($eStructure->checkChecksum(POST('checksum')) === FALSE) {

			$eContact = \mail\ContactLib::getByUnsubscribeLink($eStructure, POST('checksum'), POST('input', is_string(...)));

			if($eContact->empty() or $data->consent) {
				throw new NotExpectedAction();
			}

			$email = $eContact['email'];

		} else if(post_exists('input')) {

			// Le lien d'un mail désigne son destinataire par l'adresse chiffrée : c'est elle qui fait foi,
			// l'adresse en clair d'un formulaire se réécrit
			$email = \main\CryptLib::decrypt(POST('input'), 'mail');

			if($email === NULL) {
				throw new NotExpectedAction();
			}

			// L'adresse chiffrée se réécrit aussi : seule `key` prouve que le lien lui a été envoyé. Sans cette preuve, que les
			// liens déjà partis n'ont pas, elle ne vaut pas plus qu'une adresse tapée
			$data->isProven = hash_equals(\mail\ContactLib::getOptInKey($eStructure, $email), POST('key'));

		} else {

			// Tapée sur une page publique, l'adresse crée le contact qui accepte : elle passe par le schéma
			$fw = new \FailWatch();

			$eContact = new \mail\Contact([
				'structure' => $eStructure,
			]);
			$eContact->build(['email'], $_POST, new \PropertyList('create'));

			$fw->validate();

			$email = $eContact['email'];

		}

		// Sans preuve, l'accord peut inscrire l'adresse d'un autre : il se borne comme l'infolettre. Un refus passe toujours,
		// une personne doit pouvoir se désabonner
		if($data->consent and $data->isProven === FALSE) {

			$fw = new \FailWatch();

			\mail\ContactLib::checkThrottle();

			$fw->validate();

		}

		// Ouverte sans migration, comme pour l'infolettre : la personne qui répond n'est pas membre de la structure
		\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);

		if($data->isProven) {
			\mail\ContactLib::updateOptInByEmail($eStructure, $email, $data->consent);
		} else {
			\mail\ContactLib::registerOptIn($eStructure, $email, $data->consent);
		}

		throw new ViewAction($data);

	})
	->get('updateOptIn', function($data) {

		\user\ConnectionLib::checkLogged();

		$data->cContact = \mail\ContactLib::getByUser($data->eUserOnline);

		throw new ViewAction($data);

	})
	->post('doUpdateOptIn', function($data) {

		\user\ConnectionLib::checkLogged();

		\mail\ContactLib::updateOptIn($data->eUserOnline, POST('structures', 'array'));

		throw new ReloadAction('selling', 'Customer::optInUpdated');

	})
	->post('doNewsletter', function($data) {

		if(\mail\MailSetting::NEWSLETTER_STRUCTURE === NULL) {
			throw new NotExistsAction();
		}

		$fw = new \FailWatch();

		$eStructure = \structure\StructureLib::getById(\mail\MailSetting::NEWSLETTER_STRUCTURE);

		$e = new \mail\Contact([
			'structure' => $eStructure,
		]);
		$e->build(['email'], $_POST, new \PropertyList('create'));

		$fw->validate();

		\mail\ContactLib::checkThrottle();

		$fw->validate();

		// Le contact s'écrit sous la structure qui envoie l'infolettre, ouverte sans migration : la personne qui s'inscrit
		// n'en est pas membre, comme le client d'une boutique (`shop/page/index.p.php`)
		\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);

		\mail\ContactLib::registerNewsletter($e);

		throw new ViewAction($data);

	})
	->post('query', function($data) {

		$data->eStructure = \structure\StructureLib::getById(POST('structure'))->validate('canCommunication');

		\structure\StructureLib::connectDatabase($data->eStructure);

		$data->cContact = \mail\ContactLib::getFromQuery(POST('query'), $data->eStructure);

		$data->hasNew = post_exists('new');

		throw new \ViewAction($data);

	});
?>
