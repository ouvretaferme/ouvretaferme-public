<?php
/**
 * « Nouvelle offre », un tunnel de deux marches dans un seul formulaire : les livraisons, puis le contenu et le
 * prix. Rien ne s'écrit avant la fin, l'offre n'ayant pas de sens sans son contenu.
 */
$openOffer = function($data, string ...$tests): \pass\Offer {

	$data->eStructure = \structure\StructureLib::getById(INPUT('structure'))->validate('canRead');

	if(\pass\PassSetting::isProducerActive($data->eStructure) === FALSE) {
		throw new NotExistsAction();
	}

	// L'offre se juge avant que la page ouvre la base de la structure : seul le verrou de la comptabilité l'ouvre, le temps de
	// lire ses exercices et ses cahiers (`OfferLib::getSaleLock()`)
	$eOffer = new \pass\Offer([
		'structure' => $data->eStructure,
	])->validate(...$tests);

	\structure\StructureLib::connectDatabase($data->eStructure);

	return $eOffer;

};

$getOffer = fn($data): \pass\Offer => $openOffer($data, 'canCreate', 'acceptCreate');

// L'offre lue en base, sa structure sous le drapeau du package : jamais rendue vide au cadriciel, qui la relirait sans
// ce drapeau ni la base de la structure.
$getOfferById = function($data): \pass\Offer {

	$eOffer = \pass\OfferLib::getById(INPUT('id', 'int'));

	if($eOffer->empty()) {
		throw new NotExistsAction('pass\Offer');
	}

	if(\pass\PassSetting::isProducerActive($eOffer['structure']) === FALSE) {
		throw new NotExistsAction();
	}

	$data->eStructure = $eOffer['structure'];

	// Le contenu se lit dans la base de la structure, ouverte une fois l'offre lisible
	$eOffer->validate('canRead');

	\structure\StructureLib::connectDatabase($data->eStructure);

	return $eOffer;

};

// Une offre archivée pendant que son panneau était ouvert dit pourquoi elle ne se modifie plus
$validateUpdate = fn(\pass\Offer $e): \pass\Offer => $e->validate('acceptUpdate', onFail: fn() => throw new FailAction('pass\Offer::update.archived'));

// La recherche du contenu sert le tunnel et le panneau « Modifier l'offre », qui poste l'offre : chacun porte la
// garde de l'écriture qu'il prépare, `doCreate` ou `doUpdate`.
$getOfferContent = function($data) use($getOffer, $getOfferById, $validateUpdate): \pass\Offer {

	if(INPUT('id', '?int') !== NULL) {
		return $validateUpdate($getOfferById($data)->validate('canUpdate'));
	} else {
		return $getOffer($data);
	}

};

new \pass\OfferPage(function($data) {

		\user\ConnectionLib::checkLogged();

	})
	// La page s'ouvre aussi à qui ne peut pas encore créer d'offre, pour prendre celle de Ouvretaferme ou activer les
	// abonnements. Chaque écriture garde `acceptCreate`, par `$getOffer`
	->getCreateElement(fn($data) => $openOffer($data, 'canCreate'))
	->getElement($getOfferById)
	// Lu avant que le cadriciel construise la liste des propriétés du panneau, qui en dépend
	->applyElement(fn($data, \pass\Offer $e) => \pass\OfferLib::fillPasses($e))
	->create(function($data) {

		// Le produit d'où l'on vient, que l'offre aura déjà choisi, ou un produit vide s'il ne peut pas y entrer
		$data->eProduct = get_exists('product') ? \pass\OfferLib::getProduct($data->eStructure, GET('product', 'int')) : new \product\Product();

		if($data->e->acceptCreate() === FALSE) {
			$data->saleLock = \pass\OfferLib::getSaleLock($data->eStructure);
			$data->featureOffer = \pass\OfferLib::getFeatureOffer($data->eStructure);
			$data->hasConsole = \pass\OfferLib::hasAny($data->eStructure);
			throw new ViewAction($data, ':arrival');
		}

		// Trop nombreux, les produits ne se listent pas : la recherche du contenu les ajoute un par un (`addProduct`)
		$data->products = \pass\OfferLib::countProducts($data->eStructure);
		$data->cProduct = ($data->products <= \pass\Offer::PRODUCTS_LISTED) ? \pass\OfferLib::getProducts($data->eStructure) : new Collection();

		// Coché devant les autres, comme le contenu dans « Modifier l'offre » : la liste ne le montre pas deux fois
		if($data->eProduct->notEmpty()) {
			$data->e['cOfferProduct'] = new Collection([new \pass\OfferProduct(['product' => $data->eProduct, 'number' => NULL])]);
			$data->cProduct = $data->cProduct->find(fn(\product\Product $e) => $e->is($data->eProduct) === FALSE);
		} else {
			$data->e['cOfferProduct'] = new Collection();
		}

		// Le jour de livraison proposé est celui d'aujourd'hui.
		$data->e->merge([
			'type' => \pass\Offer::DATES,
			'deliveries' => 6,
			'frequency' => \pass\Offer::W1,
			'weekday' => (int)date('N', strtotime(\Clock::date())),
			'startsStartAt' => NULL,
			'startsEndAt' => NULL,
			'startsDelay' => NULL,
			'paymentMode' => \pass\Offer::SUBSCRIPTION,
			'payments' => 1,
			'shops' => [],
		]);

		$data->e['cShop'] = \pass\OfferLib::getShops($data->eStructure);
		\pass\OfferLib::fillWalletOnline($data->e);

		throw new ViewAction($data);

	}, validate: ['canCreate'])
	// « Activer les abonnements », depuis la page qui les présente : les droits et les refus de l'interrupteur de l'écran
	// Fonctionnalités (`feature:doUpdateContracts`), puis la création, le produit d'où l'on vient gardé. Une navigation
	// complète : l'entrée du menu change
	->post('doActivate', function($data) {

		$data->eStructure = \structure\StructureLib::getById(POST('structure'))->validate('canRead');

		if(\pass\PassSetting::isProducerActive($data->eStructure) === FALSE) {
			throw new NotExistsAction();
		}

		$eFeature = \structure\FeatureLib::readByStructure($data->eStructure)->validate('canUpdate', 'acceptUpdate');

		// Avant l'activation, qui lit les exercices et les cahiers de la structure
		\structure\StructureLib::connectDatabase($data->eStructure);

		$activate = ($eFeature['hasContracts'] === FALSE);

		if($activate) {

			$fw = new \FailWatch();

			$eFeature->build(['hasContracts'], ['hasContracts' => TRUE]);

			$fw->validate();

			\structure\FeatureLib::update($eFeature, ['hasContracts']);

		}

		$eProduct = post_exists('product') ? \pass\OfferLib::getProduct($data->eStructure, POST('product', 'int')) : new \product\Product();

		throw new RedirectAction(\pass\OfferUi::urlCreate($data->eStructure, $eProduct).($activate ? '&success=structure\\Feature::enabledContracts' : ''));

	})
	// « Modifier l'offre » : le contenu coché d'abord, puis les autres produits qui peuvent y entrer
	->update(function($data) use($validateUpdate) {

		$validateUpdate($data->e);

		$data->e['cOfferProduct'] = \pass\OfferProductLib::getByOffer($data->e);
		$data->e['cShop'] = \pass\OfferLib::getShops($data->eStructure);
		\pass\OfferLib::fillWalletOnline($data->e);

		$productIds = $data->e['cOfferProduct']->getColumnCollection('product')->getIds();

		$data->products = \pass\OfferLib::countProducts($data->eStructure);
		$data->cProduct = ($data->products <= \pass\Offer::PRODUCTS_LISTED) ?
			\pass\OfferLib::getProducts($data->eStructure)->find(fn(\product\Product $e) => in_array($e['id'], $productIds, TRUE) === FALSE) :
			new Collection();

		// « Personnaliser » s'ouvre sur les dates à venir de la liste
		if($data->e->isList()) {

			$dates = $data->e['dates'];
			$start = max(\Clock::date(), $dates[0]);

			$data->period = [
				'start' => $start,
				'end' => max($start, $dates[count($dates) - 1]),
				'weekdays' => array_values(array_unique(array_map(fn(string $date) => (int)date('N', strtotime($date)), $dates))),
			];

		} else {
			$data->period = NULL;
		}

		throw new ViewAction($data);

	}, validate: ['canUpdate'])
	// Le contenu se construit entre `build()` et l'écriture, comme à la création. L'existence d'un abonnement est relue
	// ici : un envoi forgé ne change pas les livraisons d'une offre souscrite.
	->post('doUpdate', function($data) use($getOfferById, $validateUpdate) {

		$fw = new \FailWatch();

		$data->e = $getOfferById($data);
		$validateUpdate($data->e->validate('canUpdate'));

		\pass\OfferLib::fillPasses($data->e);

		$properties = \pass\OfferLib::getPropertiesUpdate()($data->e);

		$data->e->build($properties, $_POST, new \PropertyList('update'));
		$data->e['cOfferProduct'] = \pass\OfferLib::buildProducts($data->e, POST('products', 'array', []), POST('number', 'array', []));

		$fw->validate();

		\pass\OfferLib::update($data->e, array_merge($properties, ['cOfferProduct']));

		$fw->validate();

		throw new ReloadAction('pass', 'Offer::updated');

	})
	// L'offre change de place dans la console, ou s'y replie : le geste mène à sa page, où elle dit son nouvel état. L'étape
	// `status.reactivate` juge « Réactiver ».
	->doUpdateProperties('doUpdateStatus', ['status'], fn($data) => throw new RedirectAction(\pass\OfferUi::url($data->e).match($data->e['status']) {
		\pass\Offer::ACTIVE => \pass\OfferLib::isShared($data->e) ? '?success=pass\\Offer::reactivatedShared' : '?success=pass\\Offer::reactivated',
		\pass\Offer::ARCHIVED => '?success=pass\\Offer::archived',
	}), validate: ['canUpdate'])
	// La page entière se recharge : « Partager » y parait ou en disparait, ailleurs qu'à côté de l'interrupteur
	->doUpdateProperties('doUpdateSales', ['sales'], fn($data) => throw new ReloadAction())
	// Le contenu se construit entre `build()` et l'écriture : `doCreate()` du cadriciel écrirait l'offre sans lui.
	->post('doCreate', function($data) use($getOffer) {

		$fw = new \FailWatch();

		$data->e = $getOffer($data);

		$data->e->build(\pass\OfferLib::getPropertiesCreate(), $_POST, new \PropertyList('create'));
		$data->e['cOfferProduct'] = \pass\OfferLib::buildProducts($data->e, POST('products', 'array', []), POST('number', 'array', []));

		$fw->validate();

		\pass\OfferLib::create($data->e);

		throw new RedirectAction(\pass\OfferUi::url($data->e).'?success=pass\\Offer::created');

	})
	// La recherche du contenu, quand les produits sont trop nombreux pour s'y lister : seuls ceux qui peuvent entrer
	// dans un abonnement sont proposés.
	->post('queryProduct', function($data) use($getOfferContent) {

		$getOfferContent($data);

		$ids = \pass\OfferLib::getProductIds($data->eStructure);

		// Une liste vide ne bornerait plus la recherche
		$data->cProduct = ($ids === []) ?
			new Collection() :
			\product\ProductLib::getFromQuery(POST('query'), $data->eStructure, onlyIds: $ids);

		throw new ViewAction($data);

	})
	// Le rang d'un produit choisi par la recherche, rendu seul : les cases et les quantités déjà saisies n'existent que
	// dans le formulaire
	->post('addProduct', function($data) use($getOfferContent) {

		$getOfferContent($data);

		$data->eProduct = \pass\OfferLib::getProduct($data->eStructure, POST('product', 'int'));

		if($data->eProduct->empty()) {
			throw new NotExistsAction();
		}

		throw new ViewAction($data);

	})
	// Un clic crée le lien et le montre, un second montre le même, suspendu ou non. Le client doit pouvoir lire avec qui il
	// s'engage : sans téléphone, le panneau le demande d'abord, et son envoi l'écrit avant le lien
	->write('doUpdateKey', function($data, \pass\Offer $e) {

		\pass\OfferLib::fillKey($e);

		if($e['key'] !== NULL and post_exists('phone') === FALSE) {
			$data->created = FALSE;
			throw new ViewAction($data);
		}

		if($e->hasShareLegal() === FALSE) {
			throw new FailAction('structure\Structure::notLegal', ['structure' => $data->eStructure]);
		}

		if($data->eStructure['phone'] === NULL) {

			if(post_exists('phone') === FALSE) {
				throw new ViewAction($data, ':askPhone');
			}

			$fw = new \FailWatch();

			$data->eStructure->build(['phone'], $_POST);

			// La structure peut se passer de téléphone, le lien non
			if($fw->ok() and $data->eStructure['phone'] === NULL) {
				\structure\Structure::fail('phone.check');
			}

			$fw->validate();

			\structure\StructureLib::update($data->eStructure, ['phone']);

		}

		$data->created = \pass\OfferLib::createKey($e);

		// Relue sous verrou : archivée, réglée par la cagnotte ou aux ventes fermées depuis l'ouverture du panneau, l'offre n'a pas
		// de lien
		$e->validate('acceptShare');

		throw new ViewAction($data);

	}, validate: ['canWrite', 'acceptOpenShare'])
	// Sans lien ouvert, il n'y a rien à intégrer : la page de l'offre dit où elle en est
	->read('website', function($data) {

		\pass\OfferLib::fillKey($data->e);

		if($data->e->acceptLink() === FALSE) {
			throw new RedirectAction(\pass\OfferUi::url($data->e));
		}

		$data->e['cOfferProduct'] = \pass\OfferProductLib::getByOffer($data->e);
		\pass\OfferLib::fillPublic($data->e);

		// L'écran porte le menu, qui lit la structure entière
		$data->eStructure = \structure\StructureLib::getById($data->e['structure']);
		$data->eWebsite = \website\WebsiteLib::getByStructure($data->eStructure);

		throw new ViewAction($data);

	}, validate: ['canWrite'])
	->read('deleteKey', fn($data) => throw new ViewAction($data), validate: ['canWrite', 'acceptOpenShare'])
	->write('doDeleteKey', function($data, \pass\Offer $e) {

		\pass\OfferLib::deleteKey($e);

		throw new ViewAction($data);

	}, validate: ['canWrite', 'acceptOpenShare']);
?>
