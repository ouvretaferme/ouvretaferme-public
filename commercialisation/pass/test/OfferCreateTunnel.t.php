<?php
namespace pass;

/**
 * Ce que « Nouvelle offre » dit avant l'envoi, et où il mène après (glaçon des offres du 21/12) :
 *
 * - « Continuer » refuse des dates cochées en nombre différent de celui des livraisons avec le message de l'envoi,
 *   que le tunnel porte en tête du groupe des dates (`PassOfferTunnel.next()`) ; ce refus tombe quand le nombre de
 *   livraisons rejoint celui des dates, et un autre refus des dates reste ; l'envoi les refuse aussi
 *   (`Offer::dates.count`) ;
 * - « Première livraison » dit que la date se choisit entre deux bornes, et chaque champ se lit sans les deux autres,
 *   que la création laisse vides ;
 * - « Continuer » refuse de même une fin avant le début dans « Première livraison » (`Offer::startsEndAt.order`) ;
 * - le halo de « Créer l'offre » ne survit ni à un refus dont le groupe a été caché par un autre choix, ni au retour à
 *   la marche d'avant ;
 * - une boutique qui ne peut pas vendre l'offre ouvre ses modes de règlement dans un autre onglet, sans quitter le
 *   tunnel ;
 * - une boutique cochée qui propose le virement dit que les factures ne portent pas les coordonnées bancaires ;
 * - la boutique en ligne ne se coche pas avec le règlement par la cagnotte, et la raison est déjà dans l'écran
 *   (`PassOfferForm.renderShops()`), sans attendre le refus de l'envoi (`Offer::shops.wallet`) ;
 * - sans produit choisi, la ligne de valeur sous le prix est cachée ;
 * - sous « Échéances », le texte dit ce que vaut chaque échéance et à quelle livraison elle tombe, et suit le prix et les
 *   livraisons, qui bornent aussi le choix ; la cagnotte cache le champ, et une boutique dit que la carte paie en une fois
 *   dès que l'offre a plusieurs échéances (`PassOfferForm.renderPayments()`) ;
 * - passé la première marche, la flèche de retour du titre ramène à la marche d'avant au lieu de quitter le tunnel ;
 * - la marche du contenu pose le curseur dans la recherche du produit sans ouvrir sa liste, quand un autre parcours
 *   ouvre la sienne ;
 * - l'offre créée, sa page s'ouvre.
 *
 * Les gestes sont en JavaScript : `offer.js`, la classe `MainOnboarding` de `onboarding.js` et `AutocompleteField` de
 * `form.js` tournent sous node, sur un écran simulé dont les sélecteurs sont ceux du code, et ce qu'ils lisent du
 * serveur (message, classes, champs) est pris dans la page rendue.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=pass file=OfferCreateTunnel
 */
class OfferCreateTunnelTest extends PassFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->setContracts();

		$this->setAdminOnline();

	}

	public function testDatesCountRefusedOnNext(): void {

		$document = $this->parse($this->renderCreate());

		$dates = $document->querySelector('.onboarding-step[data-step="1"] [data-wrapper="dates"]');

		if($this->assertDecorPresent($dates !== NULL, 'le groupe des dates est dans la première marche') === FALSE) {
			return;
		}

		$message = (string)$dates->getAttribute('data-count-error');

		$this->assertEquals('Choisissez autant de dates que de livraisons.', $message, 'le groupe des dates porte le message de l\'envoi');

		// `Lime.Alert.showErrors()` écrit le refus dans le premier `.form-control-label` du groupe, sinon sous la grille
		$this->assertTrue($dates->firstElementChild?->classList->contains('form-control-label') ?? FALSE, 'le refus s\'écrit en tête du groupe des dates');

		// [dates cochées, groupe affiché] => [refus montrés, marche suivante]
		$cases = [
			'2 dates pour 3 livraisons' => [[2, TRUE], [[['dates.count', $message, 'dates']], 0]],
			'4 dates pour 3 livraisons' => [[4, TRUE], [[['dates.count', $message, 'dates']], 0]],
			'3 dates pour 3 livraisons' => [[3, TRUE], [[], 1]],
			'dates cachées par « Un nombre de livraisons »' => [[0, FALSE], [[], 1]],
		];

		$shown = $this->runOffer('
			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(([checked, visible]) => {

				const errors = [];
				const form = new Element({nodes: {\'input[name="deliveries"]\': new Element({value: "3"})}});
				const dates = new Element({
					offsetParent: visible ? {} : null,
					dataset: {countError: '.json_encode($message).'},
					nodes: {\'input[name="dates[]"]:checked\': Array.from({length: checked}, () => new Element())}
				});

				Lime.Alert.showErrors = (target, list) => errors.push(target === form ? list : "un autre formulaire");
				MainOnboarding.calls = [];
				PassOfferTunnel.root = new Element({nodes: {
					form: form,
					\'.onboarding-step.is-current :is(input, select, textarea):invalid\': [],
					\'.onboarding-step.is-current [data-wrapper="dates"]\': dates
				}});

				PassOfferTunnel.next();

				return [errors.flat(), MainOnboarding.calls.filter(call => call === "next").length];

			});
		');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [refus montrés, marche suivante]');
		}

	}

	// Le refus du nombre de dates tombe quand le nombre de livraisons rejoint celui des dates cochées
	// (`PassOfferTunnel.render()`). Un autre refus des dates, que le nombre ne corrige pas, reste.
	public function testDatesRefusalClearedByDeliveries(): void {

		$count = AlertUi::getError('Offer::dates.count');

		// [dates cochées, refus montré sous les dates] => refus des dates levé
		$cases = [
			'refus du nombre, 3 dates pour 3 livraisons' => [[3, $count], TRUE],
			'refus du nombre, 2 dates pour 3 livraisons' => [[2, $count], FALSE],
			'date passée refusée, 3 dates pour 3 livraisons' => [[3, AlertUi::getError('Offer::dates.future')], FALSE],
			'aucun refus, 3 dates pour 3 livraisons' => [[3, NULL], FALSE],
		];

		$shown = $this->runOffer('
			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(([checked, message]) => {

				const hidden = [];
				const dates = new Element({
					dataset: {countError: '.json_encode($count).'},
					nodes: {
						\'input[name="dates[]"]:checked\': Array.from({length: checked}, () => new Element()),
						\'p.form-error-message\': new Element({textContent: message})
					}
				});
				const form = new Element({nodes: {\'input[name="deliveries"]\': new Element({value: "3"})}});

				PassOfferForm.render = () => null;
				Lime.Alert.hideErrors = target => hidden.push(target === dates);
				PassOfferTunnel.root = new Element({nodes: message === null ? {form: form} : {form: form, \'[data-wrapper="dates"].form-error-wrapper\': dates}});

				PassOfferTunnel.render();

				return (hidden.length === 1 && hidden[0]);

			});
		');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', refus des dates levé');
		}

	}

	// Le serveur refuse aussi des dates en nombre différent de celui des livraisons (`Offer::dates.count`)
	public function testDatesCountRefusedByServer(): void {

		$this->setClock('2026-11-29');

		// [livraisons, dates postées] => refus du nombre
		$cases = [
			'2 dates pour 3 livraisons' => [[3, ['2026-12-02', '2026-12-09']], TRUE],
			'4 dates pour 3 livraisons' => [[3, ['2026-12-02', '2026-12-09', '2026-12-16', '2026-12-23']], TRUE],
			'3 dates dont une en double, pour 3 livraisons' => [[3, ['2026-12-02', '2026-12-09', '2026-12-09']], TRUE],
			'3 dates pour 3 livraisons' => [[3, ['2026-12-02', '2026-12-09', '2026-12-16']], FALSE],
		];

		foreach($cases as $case => [[$deliveries, $dates], $refused]) {

			$eOffer = new Offer(['structure' => $this->eStructure]);

			$fw = new \FailWatch();

			$eOffer->build(OfferLib::getPropertiesCreate(), [
				'name' => 'Panier aux dates choisies',
				'type' => Offer::DATES,
				'deliveries' => $deliveries,
				'frequency' => '',
				'weekday' => NULL,
				'dates' => $dates,
				'price' => 30.0,
				'paymentMode' => Offer::SUBSCRIPTION,
			], new \PropertyList('create'));

			$this->assertEquals($refused, $fw->has('Offer::dates.count'), $case.' : '.json_encode($fw->get()));

			if($refused === FALSE) {
				$this->assertTrue($fw->ok(), $case.', témoin : aucun autre refus');
			}

		}

	}

	// La première livraison se choisit entre deux dates : « Du … au … » se lirait comme une période de livraison
	public function testStartsFieldsNamed(): void {

		$html = $this->renderCreate();

		$this->assertEquals([
			'Au choix à partir du' => ['startsStartAt', '', ''],
			'Jusqu\'au' => ['startsEndAt', '', ''],
			'Délai minimum après la souscription' => ['startsDelay', '', 'jours'],
		], $this->getStartsFields($html), 'chaque borne a son libellé, juste quand elle est vide');

		$this->assertEquals('Laissez vide pour ne pas limiter la date de la première livraison. En ligne, elle a lieu au plus tôt le lendemain de la souscription.', $this->findRendered($html, '.pass-tunnel-starts .form-info')->textContent, 'l\'aide dit ce que vaut un champ vide, et la borne de la vente en ligne');

	}

	// « Continuer » refuse une fin avant le début dans « Première livraison », avec le message de l'envoi
	// (`Offer::startsEndAt.order`), au lieu de le laisser à « Créer l'offre », une marche plus loin
	public function testStartsOrderRefusedOnNext(): void {

		$document = $this->parse($this->renderCreate());

		$starts = $document->querySelector('.onboarding-step[data-step="1"] .pass-tunnel-starts');

		if($this->assertDecorPresent($starts !== NULL, 'la première livraison est dans la première marche') === FALSE) {
			return;
		}

		$message = (string)$starts->getAttribute('data-order-error');

		$this->assertEquals(AlertUi::getError('Offer::startsEndAt.order'), $message, 'la première livraison porte le message de l\'envoi');
		$this->assertTrue($starts->querySelector('[data-wrapper~="startsEndAt"] input[name="startsStartAt"]') !== NULL and $starts->querySelector('[data-wrapper~="startsEndAt"] input[name="startsEndAt"]') !== NULL, 'les deux dates sont dans le groupe où le refus s\'écrit');
		$this->assertEquals(1, $starts->querySelectorAll('[data-wrapper~="startsEndAt"]')->length, 'un seul groupe reçoit le refus, qui ne s\'écrit qu\'une fois');

		// [début, fin, période affichée] => [refus montrés, marche suivante]
		$cases = [
			'fin avant le début' => [['2027-01-10', '2027-01-03', TRUE], [[['startsEndAt.order', $message, 'startsEndAt']], 0]],
			'fin le jour du début' => [['2027-01-10', '2027-01-10', TRUE], [[], 1]],
			'fin après le début' => [['2027-01-10', '2027-02-10', TRUE], [[], 1]],
			'sans fin' => [['2027-01-10', '', TRUE], [[], 1]],
			'sans début' => [['', '2027-01-03', TRUE], [[], 1]],
			'fin avant le début, période cachée par « Personnaliser »' => [['2027-01-10', '2027-01-03', FALSE], [[], 1]],
		];

		$shown = $this->runOffer('
			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(([start, end, visible]) => {

				const errors = [];
				const form = new Element();
				const starts = new Element({
					offsetParent: visible ? {} : null,
					dataset: {orderError: '.json_encode($message).'},
					nodes: {
						\'input[name="startsStartAt"]\': new Element({value: start}),
						\'input[name="startsEndAt"]\': new Element({value: end})
					}
				});

				Lime.Alert.showErrors = (target, list) => errors.push(target === form ? list : "un autre formulaire");
				MainOnboarding.calls = [];
				PassOfferTunnel.root = new Element({nodes: {
					form: form,
					\'.onboarding-step.is-current :is(input, select, textarea):invalid\': [],
					\'.onboarding-step.is-current .pass-tunnel-starts\': starts
				}});

				PassOfferTunnel.next();

				return [errors.flat(), MainOnboarding.calls.filter(call => call === "next").length];

			});
		');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [refus montrés, marche suivante]');
		}

	}

	// « Créer l'offre » est le seul bouton d'envoi, dans l'étape du contenu, et un refus le cercle de rouge (`form-error`,
	// form.css). Un autre choix peut ensuite cacher le groupe refusé, qu'aucune saisie ne relève plus : le halo tombe au
	// changement d'étape (`PassOfferTunnel.onStep()`), au retour comme à « Continuer ». Un nombre de dates ou un ordre
	// encore faux retient l'étape.
	public function testHaloDroppedWithHiddenRefusal(): void {

		$document = $this->parse($this->renderCreate());

		$submits = $document->querySelectorAll('.pass-tunnel [type="submit"]');

		if($this->assertDecorPresent($submits->length === 1 and $submits->item(0)->closest('.onboarding-step')?->getAttribute('data-step') === '2', 'le seul bouton d\'envoi du tunnel est dans la marche du contenu') === FALSE) {
			return;
		}

		// [geste, groupe refusé, groupe affiché] => [marche ouverte, halo de « Créer l'offre »]
		$cases = [
			'2 dates pour 3 livraisons, puis un rythme qui cache les dates' => [['next', 'dates', FALSE], [2, FALSE]],
			'2 dates pour 3 livraisons, dates encore affichées' => [['next', 'dates', TRUE], [1, TRUE]],
			'fin avant le début, puis « Personnaliser » qui cache la période' => [['next', 'starts', FALSE], [2, FALSE]],
			'fin avant le début, période encore affichée' => [['next', 'starts', TRUE], [1, TRUE]],
			'prix refusé par l\'envoi, puis retour à la marche des livraisons' => [['back', 'price', TRUE], [1, FALSE]],
		];

		$shown = $this->runOffer('
			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(([gesture, group, visible]) => {

				const form = new Element({
					classes: ["form-error"],
					nodes: {\'input[name="deliveries"]\': new Element({value: "3"})}
				});
				const dates = new Element({
					offsetParent: visible ? {} : null,
					nodes: {\'input[name="dates[]"]:checked\': [new Element(), new Element()]}
				});
				const starts = new Element({
					offsetParent: visible ? {} : null,
					nodes: {
						\'input[name="startsStartAt"]\': new Element({value: "2027-01-10"}),
						\'input[name="startsEndAt"]\': new Element({value: "2027-01-03"})
					}
				});

				PassOfferForm.render = () => null;
				Lime.Alert.showErrors = target => target.classList.toggle("form-error", true);
				PassOfferTunnel.root = new Element({
					dataset: {step: (gesture === "next") ? "1" : "2"},
					querySelectorAll: selector => (selector === ".onboarding-step") ? [new Element(), new Element()] : [],
					nodes: {
						form: form,
						\'.onboarding-step.is-current :is(input, select, textarea):invalid\': [],
						\'.onboarding-step.is-current [data-wrapper="dates"]\': (group === "dates") ? dates : null,
						\'.onboarding-step.is-current .pass-tunnel-starts\': (group === "starts") ? starts : null
					}
				});

				if(gesture === "next") {
					PassOfferTunnel.next();
				} else {
					PassOfferTunnel.back();
				}

				return [PassOfferTunnel.step, form.classList.contains("form-error")];

			});
		', onboarding: TRUE);

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [marche ouverte, halo de « Créer l\'offre »]');
		}

	}

	// Une boutique qui ne peut pas vendre l'offre mène à ses modes de règlement dans un autre onglet : le tunnel reste
	// ouvert avec sa saisie
	public function testShopSettingsOpenedAside(): void {

		$eShop = $this->createShop('Boutique sans mode de règlement', ['paymentCard' => FALSE, 'paymentOffline' => FALSE]);

		$document = $this->parse($this->renderCreate());

		$link = $document->querySelector('.pass-tunnel-shops input[name="shops[]"][value="'.$eShop['id'].'"]')?->closest('label')?->querySelector('a');

		if($this->assertDecorPresent($link !== NULL, 'la boutique sans mode de règlement porte le lien vers ses paramètres') === FALSE) {
			return;
		}

		$this->assertEquals('_blank', $link->getAttribute('target'), 'le lien s\'ouvre dans un autre onglet');

		// La page de l'adresse du lien, rendue pour de vrai, ouvre l'onglet des modes de règlement
		$url = parse_url((string)$link->getAttribute('href'));
		parse_str($url['query'] ?? '', $query);

		$this->assertEquals('/shop/configuration:update', $url['path'], 'le lien mène aux paramètres de la boutique');

		// `ShopUi::update()` lit l'onglet dans `$_GET` au rendu, que `renderView()` a rendu à son état d'avant après la page
		$getBefore = $_GET;
		$_GET = $query;

		try {
			[, $settings] = $this->renderView('shop/configuration', 'update', $query);
		} finally {
			$_GET = $getBefore;
		}

		$tabs = $this->parse($settings)->querySelector('#selling-configure');

		if($this->assertDecorPresent($tabs !== NULL and $tabs->querySelector('.tab-panel[data-tab="payment"]') !== NULL, 'les paramètres de la boutique ont un onglet des modes de règlement') === FALSE) {
			return;
		}

		$this->assertEquals('Lime.Tab.restore(this, "settings", "payment")', $tabs->getAttribute('onrender'), 'l\'onglet ouvert est celui des modes de règlement');

		// Le réglage de la recharge par carte, sous le règlement par la cagnotte, quitterait le tunnel de la même façon
		$wallet = $document->querySelector('[data-wrapper="walletOnline"] a[href^="/selling/configuration:updateWallet"]');

		if($this->assertDecorPresent($wallet !== NULL, 'le lien de la recharge par carte est dans la page') === FALSE) {
			return;
		}

		$this->assertEquals('_blank', $wallet->getAttribute('target'), 'le lien de la recharge par carte s\'ouvre dans un autre onglet');

	}

	// Un refus de l'envoi rouvre la marche des livraisons (`MainOnboarding.watchErrors()`), puis ramène le refus à
	// l'écran une fois la marche ouverte (`Lime.Alert.revealError()`) : mesuré pendant qu'elle était cachée, il était resté
	// où il était
	public function testServerRefusalReopensStepThenRevealed(): void {

		$sources = [];

		foreach([
			'MainOnboarding' => '/main/main/static/js/onboarding.js',
			'PassOfferTunnel' => '/commercialisation/pass/static/js/offer.js',
		] as $class => $file) {

			$source = file_get_contents(LIME_DIRECTORY.$file);

			$declaration = ($class === 'PassOfferTunnel') ? 'class '.$class.' extends MainOnboarding {' : 'class '.$class.' {';

			$start = strpos($source, "\n".$declaration);

			if($start === FALSE and str_starts_with($source, $declaration)) {
				$start = 0;
			}

			$end = ($start === FALSE) ? FALSE : strpos($source, "\n}\n", $start + 1);

			if($this->assertDecorPresent($start !== FALSE and $end !== FALSE, $file.' déclare la classe '.$class) === FALSE) {
				return;
			}

			$sources[] = substr($source, $start, $end - $start + 2).';';

		}

		// [marche du groupe en faute, marche ouverte] => [gestes]
		$cases = [
			'refus sur la marche des livraisons, depuis celle du contenu' => [[1, 2], [['goTo', 1], 'cadriciel']],
			'refus sur la marche ouverte' => [[2, 2], []],
		];

		$shown = $this->evalNode('
			const vm = require("vm");
			const observers = [];
			const context = vm.createContext({
				MutationObserver: class {
					constructor(callback) { observers.push(callback); }
					observe() {}
				},
				Lime: {Alert: {revealError() { context.calls.push("cadriciel"); }}},
				calls: []
			});

			vm.runInContext('.json_encode(implode("\n", $sources)).' + `
				globalThis.context = {MainOnboarding, PassOfferTunnel};
			`, context);

			const {PassOfferTunnel} = context.context;
			const shown = {};

			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(([failed, current]) => {

				context.calls = [];
				observers.length = 0;

				PassOfferTunnel.root = {dataset: {step: String(current)}, qs: () => ({})};
				PassOfferTunnel.goTo = step => context.calls.push(["goTo", step]);

				PassOfferTunnel.watchErrors();

				observers[0]([{target: {
					classList: {contains: name => name === "form-error-wrapper"},
					closest: () => ({dataset: {step: String(failed)}})
				}}]);

				return context.calls;

			});

			process.stdout.write(JSON.stringify(shown));
		');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [gestes]');
		}

	}

	/**
	 * Les coordonnées bancaires que les factures ne portent pas : la page ne le dit que si elles manquent, et l'écran ne le
	 * montre que sous une boutique cochée qui propose le virement.
	 */
	public function testMissingTransferAccountSaidUnderCheckedShop(): void {

		$eShop = $this->createShop('Boutique avec virement', ['paymentTransfer' => TRUE]);
		$eShopWithout = $this->getShop();

		$this->setTransferAccount(NULL);

		$document = $this->parse($this->renderCreate());

		$account = $document->querySelector('[data-wrapper="transferAccount"]');
		$isTransfer = fn(\shop\Shop $e): bool => $document->querySelector('.pass-tunnel-shops input[name="shops[]"][value="'.$e['id'].'"]')?->hasAttribute('data-transfer') ?? FALSE;

		if($this->assertDecorPresent($account !== NULL, 'le groupe des coordonnées bancaires est dans la page') === FALSE) {
			return;
		}

		$this->assertTrue($account->classList->contains('hide'), 'caché à l\'ouverture');
		$this->assertEquals([TRUE, FALSE], [$isTransfer($eShop), $isTransfer($eShopWithout)], 'seule la case de la boutique au virement le demande');
		$this->assertEquals('/selling/configuration:updateDocuments?id='.$this->eStructure['id'], $account->querySelector('a')?->getAttribute('href'), 'le lien mène aux documents de la structure');

		$this->setTransferAccount('IBAN du décor');

		$this->assertTrue($this->parse($this->renderCreate())->querySelector('[data-wrapper="transferAccount"]') === NULL, 'des factures qui portent les coordonnées n\'en disent rien');

		// [règlement, une boutique au virement est cochée] => groupe caché
		$cases = [
			'aucune boutique au virement' => [['subscription', FALSE], TRUE],
			'une boutique au virement cochée' => [['subscription', TRUE], FALSE],
			'par la cagnotte' => [['wallet', TRUE], TRUE],
		];

		$shown = $this->runOffer('

			const checked = new Element();
			const shops = new Element();
			const account = new Element({classes: ["hide"]});

			const form = new Element({nodes: {
				".pass-tunnel-shops": shops,
				".pass-tunnel-shops-wallet": new Element(),
				\'[data-wrapper="transferAccount"]\': account
			}});

			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(([paymentMode, isChecked]) => {
				shops.nodes = isChecked ? {"input[data-transfer]:checked": checked} : {};
				PassOfferForm.renderShops(form, paymentMode === "wallet");
				return account.classList.contains("hide");
			});

		');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', groupe caché');
		}

	}

	public function testShopsWalletSaidAtChoice(): void {

		$eShop = $this->getShop();

		$document = $this->parse($this->renderCreate());

		$shops = $document->querySelector('.pass-tunnel-shops');
		$wallet = $document->querySelector('.pass-tunnel-shops-wallet');

		if($this->assertDecorPresent($shops !== NULL and $wallet !== NULL, 'les boutiques et la raison de la cagnotte sont dans la page') === FALSE) {
			return;
		}

		$this->assertTrue($shops->querySelector('input[type="checkbox"][name="shops[]"][value="'.$eShop['id'].'"]') !== NULL, 'témoin : la case de la boutique du décor');
		$this->assertEquals('En ligne, le client ne règle pas son abonnement par sa cagnotte.', trim($wallet->textContent), 'la raison de la cagnotte');
		$this->assertTrue($wallet->classList->contains('hide'), 'la raison est cachée à l\'ouverture');

		// Le règlement choisi tour à tour, la seconde case éteinte par le serveur
		// => [boutiques cachées, raison cachée, première case éteinte, seconde case éteinte]
		$cases = [
			'à la souscription' => ['subscription', [FALSE, TRUE, FALSE, TRUE]],
			'par la cagnotte' => ['wallet', [TRUE, FALSE, TRUE, TRUE]],
			'à la souscription de nouveau' => ['subscription', [FALSE, TRUE, FALSE, TRUE]],
		];

		$shown = $this->runOffer('

			PassOfferForm.renderProducts = () => null;

			const checkboxes = [new Element({disabled: false}), new Element({disabled: true})];
			const shops = new Element({nodes: {\'input[type="checkbox"]\': checkboxes}});
			const wallet = new Element({classes: ["hide"]});
			const mode = new Element({value: ""});

			const form = new Element({nodes: {
				\'input[name="type"]:checked\': new Element({value: "dates"}),
				\'select[name="frequency"]\': new Element({value: "w1"}),
				".pass-tunnel-dates": new Element(),
				".pass-tunnel-weekday": new Element(),
				".pass-tunnel-starts": new Element(),
				".pass-tunnel-custom": new Element(),
				\'input[name="paymentMode"]:checked\': mode,
				\'[data-wrapper="walletOnline"]\': new Element(),
				".pass-tunnel-shops": shops,
				".pass-tunnel-shops-wallet": wallet
			}});

			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(paymentMode => {
				mode.value = paymentMode;
				PassOfferForm.render(form, true);
				return [shops.classList.contains("hide"), wallet.classList.contains("hide"), checkboxes[0].disabled, checkboxes[1].disabled];
			});

		');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], 'règlement '.$case.', [boutiques cachées, raison cachée, première case éteinte, seconde case éteinte]');
		}

	}

	/**
	 * Sans produit choisi, la ligne de valeur sous le prix est cachée : vide, elle garderait le filet que `form.css`
	 * pose à gauche d'une info sous un champ. Elle paraît au premier produit choisi et se cache au dernier retiré.
	 */
	public function testValueLineHiddenWithoutContent(): void {

		$document = $this->parse($this->renderCreate());

		$value = $document->querySelector('[data-wrapper="price"] .pass-tunnel-value');

		if($this->assertDecorPresent($value !== NULL, 'la ligne de valeur est sous le prix') === FALSE) {
			return;
		}

		$this->assertEquals(['', TRUE], [trim($value->textContent), $value->classList->contains('hide')], 'à l\'ouverture, [texte, cachée]');

		// Un produit à 3,40 € choisi puis retiré, pour 2 livraisons
		// => [texte, cachée]
		$cases = [
			'aucun produit' => [FALSE, ['', TRUE]],
			'un produit choisi' => [TRUE, ["Le contenu vaut 6,80\u{a0}€ pour les 2 livraisons.", FALSE]],
			'le produit retiré' => [FALSE, ['', TRUE]],
		];

		$shown = $this->runOffer('

			vm.runInContext('.json_encode(file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/number.js')).', context);
			context.document.documentElement = {lang: "fr"};

			const product = new Element({value: "1", checked: false});
			const number = new Element({value: "", disabled: true, dataset: {price: "3.40"}});
			const info = new Element({classes: ["hide"], textContent: "", dataset: {format: '.json_encode($value->getAttribute('data-format')).'}});

			const form = new Element({nodes: {
				\'.pass-tunnel-products input[name="products[]"]\': [product],
				\'input[name="number[1]"]\': number,
				\'input[name="deliveries"]\': new Element({value: "2"}),
				".pass-tunnel-value": info
			}});

			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(checked => {
				product.checked = checked;
				PassOfferForm.renderProducts(form, false);
				return [info.textContent, info.classList.contains("hide")];
			});

		');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [texte, cachée]');
		}

	}

	// Ce que la souscription écrira (`PaymentLib::build()`), dit avant que l'abonné ait choisi sa première livraison
	public function testPaymentsSaidUnderField(): void {

		// [livraisons, forme, prix, échéances] => texte
		$cases = [
			'en une fois' => [['4', 'dates', '80', '1'], "80,00\u{a0}€ à la 1re livraison."],
			'prix à centimes, en une fois' => [['6', 'dates', '29.60', '1'], "29,60\u{a0}€ à la 1re livraison."],
			'en 2 fois' => [['4', 'dates', '80', '2'], "2 échéances de 40,00\u{a0}€, à la 1re et à la 3e livraison."],
			'en 3 fois, le prix ne se divise pas' => [['4', 'dates', '80', '3'], "3 échéances d'environ 26,66\u{a0}€, à la 1re, à la 2e et à la 3e livraison."],
			'carnet en une fois' => [['4', 'count', '80', '1'], ''],
			'carnet en 2 fois' => [['4', 'count', '80', '2'], "2 échéances de 40,00\u{a0}€, une par mois à partir de la souscription."],
			'carnet en 3 fois, le prix ne se divise pas' => [['4', 'count', '80', '3'], "3 échéances d'environ 26,66\u{a0}€, une par mois à partir de la souscription."],
			'sans prix' => [['4', 'dates', '', '2'], ''],
			'sans livraison' => [['', 'dates', '80', '1'], ''],
		];

		$shown = $this->runPayments($cases, '([count, form, amount, number]) => {
			deliveries.value = count;
			type.value = form;
			price.value = amount;
			select.value = number;
			PassOfferForm.renderPayments(root, false);
			return [info.textContent, info.classList.contains("hide")];
		}');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals([$cases[$case][1], $cases[$case][1] === ''], $shown['cases'][$position], $case.', [texte, caché]');
		}

	}

	/**
	 * Une suite de gestes sur le même écran : le texte suit le prix et les livraisons, les nombres qu'ils ne permettent
	 * plus s'éteignent, et le nombre choisi se retrouve après une saisie qui n'en permettait qu'un plus petit.
	 */
	public function testPaymentsFollowDeliveriesAndPrice(): void {

		// [livraisons, prix, échéances choisies, ou NULL sans y toucher] => [échéances, texte, nombres ouverts, nombres éteints]
		$cases = [
			'3 fois choisi' => [['4', '80', '3'], ['3', "3 échéances d'environ 26,66\u{a0}€, à la 1re, à la 2e et à la 3e livraison.", 4, 8]],
			'le prix change' => [['4', '60', NULL], ['3', "3 échéances de 20,00\u{a0}€, à la 1re, à la 2e et à la 3e livraison.", 4, 8]],
			'le prix s\'efface' => [['4', '', NULL], ['3', '', 4, 8]],
			'une livraison, première frappe de « 12 »' => [['1', '60', NULL], ['1', "60,00\u{a0}€ à la 1re livraison.", 1, 11]],
			'12 livraisons' => [['12', '60', NULL], ['3', "3 échéances de 20,00\u{a0}€, à la 1re, à la 5e et à la 9e livraison.", 12, 0]],
			'2 centimes pour 24 livraisons' => [['24', '0.02', NULL], ['2', "2 échéances de 0,01\u{a0}€, à la 1re et à la 13e livraison.", 2, 10]],
			'une fois choisi à la place' => [['24', '0.02', '1'], ['1', "0,02\u{a0}€ à la 1re livraison.", 2, 10]],
			'le prix revient, le dernier choix reste' => [['24', '60', NULL], ['1', "60,00\u{a0}€ à la 1re livraison.", 12, 0]],
		];

		$shown = $this->runPayments($cases, '([count, amount, number]) => {
			deliveries.value = count;
			price.value = amount;
			if(number !== null) {
				select.value = number;
			}
			PassOfferForm.renderPayments(root, false);
			return [
				select.value,
				info.textContent,
				select.options.filter(option => option.disabled === false && option.hidden === false).length,
				select.options.filter(option => option.disabled && option.hidden).length
			];
		}');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [échéances, texte, nombres ouverts, nombres éteints]');
		}

	}

	// Le formulaire entier : le champ suit le mode de règlement, et chaque boutique dit comment la carte y paie
	public function testPaymentsFollowMode(): void {

		// [règlement, échéances] => [champ caché, « en une fois » après « carte bancaire » caché]
		$cases = [
			'en une fois' => [['subscription', '1'], [FALSE, TRUE]],
			'en 2 fois' => [['subscription', '2'], [FALSE, FALSE]],
			'par la cagnotte' => [['wallet', '2'], [TRUE, FALSE]],
			'en une fois de nouveau' => [['subscription', '1'], [FALSE, TRUE]],
		];

		$shown = $this->runPayments($cases, '([payment, number]) => {
			mode.value = payment;
			select.value = number;
			PassOfferForm.render(root, false);
			return [field.classList.contains("hide"), several.classList.contains("hide")];
		}');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [champ caché, « en une fois » après « carte bancaire » caché]');
		}

	}

	// À la création, le prix suit la valeur du contenu : le texte des échéances lit le prix que ce même rendu vient d'écrire
	public function testPaymentsReadPriceFollowingContent(): void {

		// Quantité d'un produit à 5 €, pour quatre livraisons, en 2 fois => [prix, texte des échéances]
		$cases = [
			'une unité' => ['1', ['20.00', "2 échéances de 10,00\u{a0}€, à la 1re et à la 3e livraison."]],
			'trois unités' => ['3', ['60.00', "2 échéances de 30,00\u{a0}€, à la 1re et à la 3e livraison."]],
		];

		$shown = $this->runPayments($cases, 'quantity => {
			number.value = quantity;
			select.value = "2";
			PassOfferForm.render(root, true);
			return [price.value, info.textContent];
		}');

		if($shown === NULL) {
			return;
		}

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [prix, texte des échéances]');
		}

	}

	/**
	 * Joue `$render` sur chaque cas, tour à tour sur le même écran simulé : une offre de quatre livraisons à 80 €, un
	 * produit choisi à 5 €, et le champ « Échéances » avec ses nombres et ses textes, pris dans la page rendue.
	 */
	private function runPayments(array $cases, string $render): ?array {

		$document = $this->parse($this->renderCreate());

		$info = $document->querySelector('[data-wrapper="payments"] .pass-tunnel-payments');
		$value = $document->querySelector('[data-wrapper="price"] .pass-tunnel-value');
		$options = iterator_to_array($document->querySelectorAll('[data-wrapper="payments"] select[name="payments"] option'), FALSE);

		if($this->assertDecorPresent($info !== NULL and $value !== NULL and count($options) === 12, 'le champ « Échéances », ses douze nombres et sa ligne de texte sont dans la page') === FALSE) {
			return NULL;
		}

		return $this->runOffer('

			vm.runInContext('.json_encode(file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/number.js')).', context);
			context.document.documentElement = {lang: "fr"};

			const type = new Element({value: "dates"});
			const mode = new Element({value: "subscription"});
			const deliveries = new Element({value: "4"});
			const price = new Element({value: "80"});
			const number = new Element({value: "1", dataset: {price: "5"}});

			const field = new Element();
			const info = new Element({classes: ["hide"], textContent: "", dataset: {formats: '.json_encode($info->getAttribute('data-formats')).'}});
			const select = new Element({
				value: "1",
				options: '.json_encode(array_map(fn(\Dom\Element $option) => $option->getAttribute('value'), $options)).'.map(value => new Element({value: value, hidden: false, disabled: false}))
			});

			const several = new Element({classes: ["hide"]});

			const root = new Element({nodes: {
				\'input[name="type"]:checked\': type,
				\'input[name="paymentMode"]:checked\': mode,
				\'input[name="deliveries"]\': deliveries,
				\'input[name="price"]\': price,
				\'.pass-tunnel-products input[name="products[]"]\': [new Element({value: "1", checked: true})],
				\'input[name="number[1]"]\': number,
				".pass-tunnel-value": new Element({dataset: {format: '.json_encode($value->getAttribute('data-format')).'}}),
				\'[data-wrapper="payments"]\': field,
				\'select[name="payments"]\': select,
				".pass-tunnel-payments": info,
				".pass-tunnel-card-several": [several]
			}});

			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map('.$render.');

		');

	}

	/**
	 * La flèche de retour du titre ramène à la marche d'avant, la saisie gardée, au lieu de quitter le tunnel. Son
	 * écoute passe avant le délégué des liens de `ajax.js`, en capture sur `window`.
	 */
	public function testBackArrowStepsBack(): void {

		[, , $template] = $this->renderView('pass/offer', 'create', ['structure' => (string)$this->eStructure['id']]);

		$link = $this->parse((string)$template->mainTitle)->querySelector('.util-page-header-back[href]');

		if($this->assertDecorPresent($link !== NULL, 'le titre porte la flèche de retour') === FALSE) {
			return;
		}

		// [marche, Ctrl, clic sur la flèche, parcours de l'offre] => [retours, lien arrêté, propagation arrêtée]
		$cases = [
			'deuxième marche' => [[2, FALSE, TRUE, TRUE], [1, TRUE, TRUE]],
			'première marche' => [[1, FALSE, TRUE, TRUE], [0, FALSE, FALSE]],
			'deuxième marche, Ctrl enfoncée' => [[2, TRUE, TRUE, TRUE], [0, FALSE, FALSE]],
			'deuxième marche, clic ailleurs' => [[2, FALSE, FALSE, TRUE], [0, FALSE, FALSE]],
			'un autre parcours ouvert' => [[2, FALSE, TRUE, FALSE], [0, FALSE, FALSE]],
		];

		$shown = $this->runOffer('

			const listeners = windowListeners.filter(([type]) => type === "click");
			shown.capture = listeners.map(([, , capture]) => capture === true);

			const link = new Element();

			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(([step, ctrl, onLink, offer]) => {

				MainOnboarding.calls = [];
				MainOnboarding.current = offer ? PassOfferTunnel : MainOnboarding;
				PassOfferTunnel.root = new Element({isConnected: true, dataset: {step: String(step)}});

				const target = new Element({closest: selector => (onLink && selector === ".util-page-header-back[href]") ? link : null});
				const e = {target: target, ctrlKey: ctrl, metaKey: false, prevented: false, stopped: false};
				e.preventDefault = () => { e.prevented = true; };
				e.stopPropagation = () => { e.stopped = true; };

				listeners.forEach(([, listener]) => listener(e));

				return [MainOnboarding.calls.filter(call => call === "back").length, e.prevented, e.stopped];

			});

		');

		if($shown === NULL) {
			return;
		}

		$this->assertEquals([TRUE], $shown['capture'], 'une seule écoute du clic sur window, en capture');

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [retours, lien arrêté, propagation arrêtée]');
		}

	}

	/**
	 * La marche du contenu s'ouvre le curseur dans la recherche du produit, vide, sans que sa liste s'ouvre et couvre
	 * les champs suivants, quand un autre parcours garde sa liste ouverte à l'arrivée sur la marche (le plan de la
	 * ferme, l'inscription à l'AMAP). `MainOnboarding.goTo()`, `PassOfferTunnel` et `AutocompleteField` tournent tels
	 * quels sur un champ simulé, qui ne reçoit `focusin` qu'en prenant le curseur ; la recherche est réduite à un compteur.
	 */
	public function testProductSearchFocusedClosed(): void {

		// Trop nombreux pour être listés, les produits ne s'ajoutent que par la recherche, premier champ de la marche
		for($product = 1; $product <= Offer::PRODUCTS_LISTED + 1; $product++) {
			$this->createProduct('Produit '.$product);
		}

		$document = $this->parse($this->renderCreate());

		$input = $document->querySelector('.onboarding-step[data-step="2"] input:not([type="radio"]):not([type="checkbox"]):not([type="hidden"])');

		if($this->assertDecorPresent($input !== NULL, 'la marche du contenu a un champ de saisie') === FALSE) {
			return;
		}

		$this->assertEquals('pass-tunnel-product', $input->getAttribute('id'), 'le premier champ de la marche du contenu est la recherche du produit');
		$this->assertTrue($input->hasAttribute('data-autocomplete-field'), 'la recherche du produit est une autocomplétion');

		// [parcours, valeur, défilement] => [curseur posé, recherches, options du focus, retenue levée]
		$cases = [
			'champ vide, ouverture' => [['PassOfferTunnel', '', FALSE], [TRUE, 0, ['preventScroll' => TRUE], TRUE]],
			'champ vide, marche suivante' => [['PassOfferTunnel', '', TRUE], [TRUE, 0, ['preventScroll' => FALSE], TRUE]],
			'produit déjà choisi' => [['PassOfferTunnel', 'Panier', FALSE], [FALSE, 0, NULL, TRUE]],
			'champ vide d\'un autre parcours, qui ouvre sa liste' => [['OtherOnboarding', '', TRUE], [TRUE, 1, ['preventScroll' => FALSE], TRUE]],
			'valeur choisie dans un autre parcours' => [['OtherOnboarding', 'Panier', TRUE], [FALSE, 0, NULL, TRUE]],
		];

		$sources = [];

		foreach([
			'AutocompleteField' => '/framework/util/static/js/form.js',
			'MainOnboarding' => '/main/main/static/js/onboarding.js',
			'PassOfferTunnel' => '/commercialisation/pass/static/js/offer.js',
		] as $class => $file) {

			$source = file_get_contents(LIME_DIRECTORY.$file);

			$declaration = ($class === 'PassOfferTunnel') ? 'class '.$class.' extends MainOnboarding {' : 'class '.$class.' {';

			$start = strpos($source, "\n".$declaration);

			if($start === FALSE and str_starts_with($source, $declaration)) {
				$start = 0;
			}

			$end = ($start === FALSE) ? FALSE : strpos($source, "\n}\n", $start + 1);

			if($this->assertDecorPresent($start !== FALSE and $end !== FALSE, $file.' déclare la classe '.$class) === FALSE) {
				return;
			}

			$sources[] = substr($source, $start, $end - $start + 2).';';

		}

		$shown = $this->evalNode('
			const vm = require("vm");
			const context = vm.createContext({setTimeout: () => null});
			vm.runInContext(`
				const document = {
					activeElement: null,
					body: {matches: () => false},
					addEventListener() {}
				};
			` + '.json_encode(implode("\n", $sources)).' + `
				class OtherOnboarding extends MainOnboarding {
				}
				globalThis.context = {document, AutocompleteField, MainOnboarding, PassOfferTunnel, OtherOnboarding};
			`, context);

			const {document, AutocompleteField, MainOnboarding, PassOfferTunnel, OtherOnboarding} = context.context;
			const tunnels = {PassOfferTunnel, OtherOnboarding};
			PassOfferTunnel.renderPreview = () => null;
			const queries = [];
			AutocompleteField.query = input => queries.push(input.id);
			AutocompleteField.isFullscreen = () => false;

			const input = {id: '.json_encode($input->getAttribute('id')).', value: "", options: null, dataset: {autocompleteField: '.json_encode($input->getAttribute('data-autocomplete-field')).'}, attributes: {}, listeners: {}};
			input.setAttribute = (name, value) => { input.attributes[name] = value; };
			input.hasAttribute = name => (name in input.attributes);
			input.setSelectionRange = () => null;
			input.addEventListener = (type, listener) => { (input.listeners[type] ??= []).push(listener); };
			input.focus = (options) => {
				input.options = options ?? null;
				if(document.activeElement !== input) {
					document.activeElement = input;
					(input.listeners.focusin ?? []).forEach(listener => listener());
				}
			};

			AutocompleteField.start(input);

			// Chaque marche retire du formulaire le halo du refus (`PassOfferTunnel.onStep()`)
			const classes = new Set(["form-error"]);
			const form = {classList: {contains: name => classes.has(name), remove: name => classes.delete(name)}};

			const root = {
				dataset: {},
				qs: selector => (selector === "form") ? form : (selector.startsWith(".onboarding-step.is-current input") ? input : null),
				qsa: () => [],
				querySelectorAll: () => [{}, {}]
			};

			const shown = {};

			shown.cases = '.json_encode(array_values(array_map(fn($case) => $case[0], $cases))).'.map(([tunnel, value, scroll]) => {
				document.activeElement = null;
				queries.length = 0;
				input.value = value;
				input.options = null;
				tunnels[tunnel].root = root;
				tunnels[tunnel].goTo(2, scroll);
				return [document.activeElement === input, queries.length, input.options, AutocompleteField.focusQuiet === null];
			});

			document.activeElement = null;
			queries.length = 0;
			input.focus();
			shown.witness = queries.length;

			process.stdout.write(JSON.stringify(shown));
		');

		if($shown === NULL) {
			return;
		}

		$this->assertEquals(1, $shown['witness'], 'témoin : un curseur posé hors du tunnel ouvre la liste');

		foreach(array_keys($cases) as $position => $case) {
			$this->assertEquals($cases[$case][1], $shown['cases'][$position], $case.', [curseur posé, recherches, options du focus, retenue levée]');
		}

	}

	/** L'unité qu'une structure a écrite avec une apostrophe ou une esperluette se lit telle quelle à côté de la quantité. */
	public function testContentUnitAsWritten(): void {

		$eProduct = $this->createProduct('Confiture du décor', ['unit' => $this->createUnit('p\'tit&co')]);

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>'.new OfferUi()->getContentProduct(new \util\FormUi(), $eProduct, TRUE, 1.0));

		$unit = new \DOMXPath($document)->query('//*[@data-product="'.$eProduct['id'].'"]//*[@class="input-group-unit"]')->item(0);

		$this->assertEquals('p\'tit&co', $unit?->textContent, 'l\'unité du produit, à côté de sa quantité');

	}

	public function testCreatedOfferOpened(): void {

		$productId = (string)$this->getProductContent()['id'];

		$action = $this->runOpen(fn() => $this->runPage('pass/offer', 'doCreate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'name' => 'Panier créé par le tunnel',
			'type' => Offer::DATES,
			'deliveries' => '6',
			'frequency' => Offer::W1,
			'weekday' => '2',
			'startsStartAt' => '',
			'startsEndAt' => '',
			'startsDelay' => '',
			'price' => '30',
			'paymentMode' => Offer::SUBSCRIPTION,
			'products' => [$productId],
			'number' => [$productId => '1'],
		]));

		$eOffer = Offer::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereName('Panier créé par le tunnel')
			->get();

		$this->assertTrue($eOffer->notEmpty(), 'l\'offre est écrite : '.json_encode($this->describeAction($action)));

		$this->assertEquals(
			[\RedirectAction::class, '/ferme/'.$this->eStructure['id'].'/abonnements/offre/'.$eOffer['id'].'?success=pass\\Offer::created', 'HTTP/1.1 301 Moved Permanently'],
			$this->describeAction($action),
			'la page de l\'offre créée'
		);

		$eOffer['structure'] = $this->eStructure;

		$this->assertTrue(str_contains($this->renderOfferPage($eOffer)[2]->mainTitle, 'Panier créé par le tunnel'), 'qui s\'ouvre à son nom');

	}

	// Sans produit à vendre, la marche du contenu dit qu'il en faut un et ne montre aucun champ : le décor pose le sien
	private function renderCreate(): string {

		$this->getProduct();

		$this->assertDecorPresent(OfferLib::countProducts($this->eStructure) > 0, 'un produit peut entrer dans l\'offre');

		return $this->renderView('pass/offer', 'create', ['structure' => (string)$this->eStructure['id']])[1];

	}

	private function parse(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
	}

	/*
	 * `offer.js` en entier, sur un `MainOnboarding` réduit à ce que `PassOfferTunnel` en lit et qui compte ses
	 * marches, ou sur le vrai (`$onboarding`), qui mène « Continuer » jusqu'au changement de marche. Un élément simulé
	 * rend, pour un sélecteur, le nœud ou la liste posés sous ce sélecteur exact : un sélecteur changé dans `offer.js`
	 * ne trouve plus rien et le cas rougit.
	 */
	private function runOffer(string $script, bool $onboarding = FALSE): ?array {

		$parent = $onboarding ?
			file_get_contents(LIME_DIRECTORY.'/main/main/static/js/onboarding.js') :
			'class MainOnboarding {
				static current = null;
				static root = null;
				static calls = [];
				static get form() { return this.root.qs("form"); }
				static get step() { return parseInt(this.root.dataset.step); }
				static next() { MainOnboarding.calls.push("next"); }
				static back() { MainOnboarding.calls.push("back"); }
			}';

		return $this->evalNode('
			const vm = require("vm");

			class Element {

				constructor(properties = {}) {
					this.dataset = {};
					this.offsetParent = {};
					this.nodes = {};
					Object.assign(this, properties);
					const classes = new Set(properties.classes ?? []);
					this.classList = {
						contains: name => classes.has(name),
						remove: name => classes.delete(name),
						toggle: (name, force = classes.has(name) === false) => {
							if(force) {
								classes.add(name);
							} else {
								classes.delete(name);
							}
							return force;
						}
					};
				}

				qs(selector, callback) {
					const node = this.nodes[selector] ?? null;
					if(node !== null && callback) {
						callback(node);
					}
					return node;
				}

				qsa(selector, callback) {
					const list = this.nodes[selector] ?? [];
					if(callback) {
						list.forEach(callback);
					}
					return list;
				}

			}

			const windowListeners = [];
			const context = vm.createContext({
				Element: Element,
				Lime: {Alert: {showErrors() {}, hideErrors() {}}},
				window: {addEventListener: (...listener) => windowListeners.push(listener)},
				document: {delegateEventListener() {}}
			});

			vm.runInContext('.json_encode($parent."\n".file_get_contents(LIME_DIRECTORY.'/commercialisation/pass/static/js/offer.js')).' + `
				globalThis.context = {MainOnboarding, PassOfferForm, PassOfferTunnel};
			`, context);

			const {MainOnboarding, PassOfferForm, PassOfferTunnel} = context.context;
			const {Lime} = context;
			const shown = {};
			'.$script.'
			process.stdout.write(JSON.stringify(shown));
		');

	}

}
?>
