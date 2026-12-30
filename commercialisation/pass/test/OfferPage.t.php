<?php
namespace pass;

/**
 * La page d'une offre (`/ferme/{id}/abonnements/offre/{offer}`), ouverte depuis l'onglet « Offres » :
 *
 * - ses rangées disent ses livraisons et leur prix, la période où elle commence, son contenu, son règlement, les boutiques où
 *   elle se vend, à part de celles qui ne la vendent plus, et ses dates fermées à venir ; ce qui n'a rien à dire ne s'écrit
 *   pas ;
 * - la ligne de l'onglet met en gras le nom et le prix de chaque offre, avec ou sans abonné, et nomme sous le nom les seules
 *   boutiques qui la vendent ; au téléphone, elle garde « Ajouter un abonné » au glissé, sans sa roue ;
 * - sans abonnement en cours, sa page propose « Ajouter un abonné » et « Partager le lien d'abonnement », chacun tant que
 *   l'offre et le compte le permettent ;
 * - ses abonnements en cours sont les siens seuls, chacun avec ce qui lui reste à livrer, sa prochaine livraison et son
 *   règlement ; les terminés et les résiliés suivent dans un pli fermé ;
 * - au téléphone, la ligne d'un abonné nomme sa prochaine livraison, ici comme sous « Abonnés », les colonnes n'y ayant pas
 *   de tête ;
 * - la fiche d'un abonné s'ouvre avec l'origine qui y ramène ;
 * - « Ventes » dit où en sont celles de chaque offre, dans l'onglet et sur sa page, et porte l'interrupteur qui les ouvre ou les
 *   ferme, inerte pour qui n'administre pas ; une offre qui ne reçoit plus d'abonné y est « Terminées », sans « Ajouter un
 *   abonné » ;
 * - sous l'adresse d'une autre structure, l'offre n'a pas de page ;
 * - le nombre de requêtes de l'onglet ne dépend pas du nombre d'offres.
 *
 * L'offre archivée est dans `OfferUpdate`, les gestes lus par un compte qui n'écrit pas et les requêtes selon les abonnés dans
 * `Console`, la livraison restée sur une date fermée dans `DeliveryClosedDate`.
 *
 * Les abonnés souscrivent le lundi 30 novembre 2026, et l'offre livre le mardi.
 *
 * Lancement : dev/test package=pass file=OfferPage
 */
class OfferPageTest extends DeliveryDateFixtureTest {

	const SUBSCRIBED = '2026-11-30';

	const COUNT = [
		'name' => 'Carnet du stand',
		'type' => Offer::COUNT,
		'deliveries' => 2,
		'price' => 20.0,
	];

	/** Une offre à rythme choisie par deux boutiques, dont l'une n'a plus de mode de règlement, et un carnet sans boutique. */
	public function testRecord(): void {

		$this->setClock(self::SUBSCRIBED);
		$this->setContracts();

		$eShop = $this->createShop('Boutique du marché');
		$eShopRefused = $this->createShop('Boutique par carte', ['paymentOffline' => FALSE]);
		$this->createShop('Boutique sans abonnement');

		$eOffer = $this->createOffer(['startsStartAt' => '2026-12-28']);
		$eOfferCount = $this->createOffer(self::COUNT);

		// Sans build() : la boutique par carte a été choisie quand la structure encaissait encore, et la date passée fermée
		// en son temps
		Offer::model()->update($eOffer, [
			'shops' => [$eShop['id'], $eShopRefused['id']],
			'closedDates' => ['2026-11-24', '2027-01-05'],
		]);

		$content = 'Courgette du décor 1 kg, Salade du décor 2 kg par livraison';

		$price = 'pour '.self::readRendered(\util\TextUi::money(30.0)).' chaque mardi';
		$priceCount = 'pour '.self::readRendered(\util\TextUi::money(20.0)).' '.s("sans date fixée");

		$this->assertEquals([
			s("Livraisons") => '6 '.$price,
			'Ventes' => s("Ouvertes"),
			s("Première livraison") => 'À partir du 28 décembre',
			s("Contenu") => $content,
			'Règlement' => s("En une fois"),
			'Boutique' => 'Boutique du marché',
			'Ne vend plus l\'offre' => 'Boutique par carte',
			'Date fermée' => 'Mardi 5 janvier 2027',
		], $this->readRecord($eOffer), 'l\'offre à rythme');

		$this->assertEquals([
			s("Livraisons") => '2 '.$priceCount,
			'Ventes' => s("Ouvertes"),
			s("Contenu") => $content,
			'Règlement' => s("En une fois"),
		], $this->readRecord($eOfferCount), 'le carnet n\'a que les rangées qui ont quelque chose à dire');

		$deliveries = '6 livraisons '.$price.' · règlement en une fois';
		$deliveriesCount = '2 livraisons '.$priceCount.' · règlement en une fois';

		$rows = array_column(array_map(fn(array $row) => array_map(self::readRendered(...), $row), $this->getListRows($this->renderOffers(), 'pass-offers-list')), NULL, 0);

		$this->assertEquals([
			['Panier du décor Boutique du marché', '', $deliveries],
			['Carnet du stand', '', $deliveriesCount],
		], array_map(fn(string $name) => array_slice($rows[$name] ?? [], 0, 3), ['Panier du décor Boutique du marché', 'Carnet du stand']), 'l\'onglet nomme sous l\'offre la boutique qui la vend, et dit ses livraisons, leur rythme et son règlement');

		$readPhone = function(): array {

			$cards = $this->getPhoneRows($this->renderOffers(), 'pass-offers-list');

			return array_column(array_map(fn(array $card) => [$card[0][0], $card], $cards), 1, 0);

		};

		$cards = $readPhone();

		$this->assertEquals([
			[['Panier du décor Boutique du marché', $deliveries, 'Ventes '.s("Ouvertes")], [], [s("Ajouter un abonné")]],
			[['Carnet du stand', $deliveriesCount, 'Ventes '.s("Ouvertes")], [], [s("Ajouter un abonné")]],
		], [$cards['Panier du décor Boutique du marché'] ?? NULL, $cards['Carnet du stand'] ?? NULL], 'au téléphone, la carte dit la même chose, et un abonné s\'ajoute au glissé');

		$readName = fn(): ?string => array_find(array_column($this->getListRows($this->renderOffers(), 'pass-offers-list'), 0), fn(string $name) => str_starts_with($name, 'Panier du décor'));

		// Sans build(), comme plus haut
		Offer::model()->update($eOffer, ['shops' => [$eShop['id'], $this->createShop('Boutique du pont')['id']]]);

		$this->assertEquals('Panier du décor Boutique du marché, Boutique du pont', $readName(), 'deux boutiques la vendent');

		Offer::model()->update($eOffer, [
			'shops' => [$eShopRefused['id'], $this->createShop('Autre boutique par carte', ['paymentOffline' => FALSE])['id']],
			'closedDates' => ['2027-01-05', '2027-01-12'],
		]);

		$this->assertEquals([s("Livraisons"), 'Ventes', s("Première livraison"), s("Contenu"), 'Règlement', 'Ne vendent plus l\'offre', 'Dates fermées'], array_keys($this->readRecord($eOffer)), 'deux boutiques qui ne la vendent plus et deux dates fermées : leurs rangées s\'accordent');
		$this->assertEquals('Panier du décor', $readName(), 'aucune boutique ne la vend plus : l\'onglet n\'en nomme pas');

	}

	/** Une offre suivie, une sans abonné, et une archivée qui livre encore le sien. */
	public function testNameAndPriceStrong(): void {

		$this->setClock(self::SUBSCRIBED);

		$this->subscribe($this->createOffer(['name' => 'Panier suivi']), ['startAt' => '2026-12-01'], $this->createCustomer('Ana', 'Blanc'));

		$this->createOffer(['name' => 'Panier sans abonné', 'price' => 42.0]);

		$ePassArchived = $this->subscribe($this->createOffer(['name' => 'Panier archivé']), ['startAt' => '2026-12-01'], $this->createCustomer('Luc', 'Morel'));

		$this->archive($ePassArchived['offer']);

		$html = $this->renderOffers();

		$rows = array_map(
			fn(\Dom\Element $row) => array_map(fn(\Dom\Element $strong) => self::readRendered($strong->innerHTML), iterator_to_array($row->querySelectorAll('b'), FALSE)),
			iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-offers-list > .util-table-row'), FALSE)
		);

		$price = self::readRendered(\util\TextUi::money(30.0));

		$this->assertEquals([
			'Panier suivi' => ['Panier suivi', '1', $price],
			'Panier sans abonné' => ['Panier sans abonné', self::readRendered(\util\TextUi::money(42.0))],
			'Panier archivé' => ['Panier archivé', '1', $price],
		], array_replace(array_fill_keys(['Panier suivi', 'Panier sans abonné', 'Panier archivé'], NULL), array_column(array_map(fn(array $row) => [$row[0], $row], $rows), 1, 0)), 'le nom et le prix de chacune, et le nombre d\'abonnés de celles qui en ont');

		$cards = array_column($this->getPhoneRows($html, 'pass-offers-list'), 1);

		$this->assertEquals([1, 2], [count(array_keys($cards, [], TRUE)), count(array_keys($cards, ['1 '.p("abonné", "abonnés", 1)], TRUE))], 'au téléphone, le nombre est au bout du nom, et une offre sans abonné n\'en dit rien');

	}

	/** Le nom d'une offre et celui de sa boutique se lisent tels quels. */
	public function testNamesAreText(): void {

		$this->setClock(self::SUBSCRIBED);

		$eShop = $this->createShop('Boutique du marché');
		$eOffer = $this->createOffer();

		// Sans build() ni ShopLib : des noms que les formulaires ne laissent pas tous passer
		\shop\Shop::model()->update($eShop, ['name' => 'Boutique <i>du</i> marché & co']);
		Offer::model()->update($eOffer, ['name' => 'Panier <i>du</i> décor & co', 'shops' => [$eShop['id']]]);

		$html = $this->renderOffers();

		$this->assertEquals(
			['Panier <i>du</i> décor & co Boutique <i>du</i> marché & co', 0],
			[$this->getListRows($html, 'pass-offers-list')[0][0], self::parseRendered($html)->querySelectorAll('.pass-offers-list i')->length],
			'leurs balises s\'affichent sans s\'appliquer'
		);

	}

	/**
	 * Le bloc d'une offre sans abonnement en cours, et les gestes qu'il propose : l'offre à la cagnotte ne se partage pas,
	 * l'archivée se réactive d'abord, et un compte qui ne vend pas n'a aucun geste.
	 */
	public function testEmptyBlock(): void {

		$this->setClock(self::SUBSCRIBED);
		$this->setContracts();

		$eOffer = $this->createOffer();
		$eOfferWallet = $this->createOffer(['name' => 'Panier à la cagnotte', 'paymentMode' => Offer::WALLET]);
		$eOfferArchived = $this->createOffer(['name' => 'Panier archivé']);

		$this->archive($eOfferArchived);

		$subscribe = s("Ajouter un abonné");
		$gestures = [$subscribe, s("Partager le lien d'abonnement")];

		$html = $this->renderOfferPage($eOffer)[1];

		$this->assertEquals($gestures, $this->readEmpty($html), 'les deux gestes');
		$this->assertEquals([PassUi::urlCreate($eOffer), ['/pass/offer:doUpdateKey', (string)$eOffer['id']]], [
			$this->findRendered($html, '.util-block-empty .btn-primary')->getAttribute('href'),
			array_map($this->findRendered($html, '.util-block-empty .btn-outline-primary')->getAttribute(...), ['data-ajax', 'post-id']),
		], 'sur cette offre');
		$this->assertEquals([s("Abonnements")], $this->getTitles($html), 'le titre ne compte pas zéro');

		$this->assertEquals([$subscribe], $this->readEmpty($this->renderOfferPage($eOfferWallet)[1]), 'à la cagnotte, l\'abonné s\'ajoute, et le lien ne se partage pas');

		$html = $this->renderOfferPage($eOfferArchived)[1];

		$this->assertEquals([[], [s("Réactiver") => TRUE]], [$this->readEmpty($html), $this->getDiscs($html)], 'archivée, elle n\'a que « Réactiver », dans ses gestes');

		// Sans build() : une structure école est posée par le groupe qui l'affilie, aucun formulaire ne propose cette valeur
		\structure\Structure::model()->update($this->eStructure, ['producerType' => \structure\Structure::SCHOOL]);

		$this->runAsReader(function() use($eOffer) {

			$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

			$this->assertEquals([TRUE, FALSE], [$eStructure->canSelling(), $eStructure->canWriteSelling()], 'témoin : le compte lit les ventes sans y écrire');
			$this->assertEquals([], $this->readEmpty($this->renderOfferPage($eOffer)[1]), 'ce compte lit le bloc, sans geste');

		});

	}

	/**
	 * Le 8 décembre, cinq abonnés : l'une a tout réglé et a eu sa première livraison ; l'un doit son échéance du jour ; un autre
	 * a tout réglé, et sa première livraison est en retard ; l'une, en trois fois, est en retard de la première ; la dernière ne
	 * doit rien avant le 15. La première a aussi un carnet, sur une autre offre.
	 */
	public function testSubscribers(): void {

		$this->setClock(self::SUBSCRIBED);

		$customers = [
			'Ana' => $this->createCustomer('Ana', 'Blanc'),
			'Luc' => $this->createCustomer('Luc', 'Morel'),
			'Marc' => $this->createCustomer('Marc', 'Petit'),
			'Rose' => $this->createCustomer('Rose', 'Vidal'),
			'Zoé' => $this->createCustomer('Zoé', 'Aubert'),
		];

		$eOffer = $this->createOffer();
		$eOfferCount = $this->createOffer(self::COUNT);

		$passes = [
			'Ana' => $this->subscribe($eOffer, ['startAt' => '2026-12-01'] + $this->getPaid(self::SUBSCRIBED), $customers['Ana']),
			'Luc' => $this->subscribe($eOffer, ['startAt' => '2026-12-08'], $customers['Luc']),
			'Marc' => $this->subscribe($eOffer, ['startAt' => '2026-12-01'] + $this->getPaid(self::SUBSCRIBED), $customers['Marc']),
			'Rose' => $this->subscribe($eOffer, ['startAt' => '2026-12-01', 'payments' => 3], $customers['Rose']),
			'Zoé' => $this->subscribe($eOffer, ['startAt' => '2026-12-15'], $customers['Zoé']),
		];

		$ePassCount = $this->subscribe($eOfferCount, ['startAt' => NULL] + $this->getPaid(self::SUBSCRIBED), $customers['Ana']);

		$this->setClock('2026-12-01');
		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($passes['Ana'], '2026-12-01')), 'décor : la première livraison faite');

		$this->setClock('2026-12-08');

		$html = $this->renderOfferPage($eOffer)[1];

		$late = $this->getShortDate('2026-12-01');
		$lateCell = s("{value} en retard", $late).' '.s("Livraison du {value} en retard", mb_lcfirst($late));

		// Une prochaine livraison se dit deux fois, dans la table et sur la carte du téléphone
		$getNext = fn(string $date): string => $this->getShortDate($date).' '.s("prochaine livraison le {value}", mb_lcfirst($this->getShortDate($date)));

		$this->assertEquals([
			['Ana BLANC', '5', $getNext('2026-12-08'), s("Réglé en entier"), ''],
			['Luc MOREL', '6', $getNext('2026-12-08'), s("{value} à régler", \util\TextUi::money(30.0)), ''],
			['Marc PETIT', '6', $lateCell, s("Réglé en entier"), ''],
			['Rose VIDAL', '6', $lateCell, s("{value} en retard", \util\TextUi::money(10.0)), ''],
			['Zoé AUBERT', '6', $getNext('2026-12-15'), html_entity_decode(s("Prochaine échéance le&nbsp;{value}", '15/12/2026')), ''],
		], $this->getListRows($html, 'pass-subscribers'), 'chaque abonnement de l\'offre, par nom de client');

		$this->assertEquals(array_values(array_map(fn(Pass $ePass) => PassUi::url($ePass).'?origin=offer', $passes)), $this->getSubscriberUrls($html), 'chaque ligne ouvre sa fiche, qui saura revenir');
		$this->assertEquals([s("Abonnements").' 5'], $this->getTitles($html), 'un seul titre : personne n\'a terminé');

		$html = $this->renderOfferPage($eOfferCount)[1];

		$this->assertEquals([['Ana BLANC', '2', s("À la demande"), s("Réglé en entier"), '']], $this->getListRows($html, 'pass-subscribers'), 'l\'autre offre n\'a que le carnet');
		$this->assertEquals([PassUi::url($ePassCount).'?origin=offer'], $this->getSubscriberUrls($html), 'et sa fiche');

	}

	/** La même abonnée sur la page de son offre et sous « Abonnés », au bureau puis au téléphone. */
	public function testNextDeliveryNamed(): void {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createOffer();
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-08'] + $this->getPaid(self::SUBSCRIBED), $this->createCustomer('Ana', 'Blanc'));

		// Ce que chaque largeur masque
		$hidden = [
			'bureau' => '.util-table-stack-card-only',
			'téléphone' => '.util-table-stack-table-only, .hide-sm-down',
		];

		$read = fn(string $html): array => array_map(function(string $selector) use($html, $ePass): string {

			$row = $this->findRendered($html, '.util-table-row:has(a[href^="'.PassUi::url($ePass).'?"])');

			foreach(iterator_to_array($row->querySelectorAll($selector), FALSE) as $element) {
				$element->remove();
			}

			return self::readRendered($row->innerHTML);

		}, $hidden);

		$this->assertEquals([
			'bureau' => 'Ana BLANC 6 Mar. 8 déc. Réglé en entier',
			'téléphone' => 'Ana BLANC 6 prochaine livraison le mar. 8 déc. Réglé en entier',
		], $read($this->renderOfferPage($eOffer)[1]), 'sur la page de l\'offre');

		$this->assertEquals([
			'bureau' => 'Ana BLANC 6 Panier du décor Mar. 8 déc. Réglé en entier',
			'téléphone' => 'Ana BLANC 6 Panier du décor prochaine livraison le mar. 8 déc. Réglé en entier',
		], $read($this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'passes'])[1]), 'sous « Abonnés »');

	}

	/** Un carnet que l'une a terminé, et que l'un a résilié après sa première livraison : personne ne l'a plus en cours. */
	public function testEnded(): void {

		$this->setClock(self::SUBSCRIBED);

		$eCustomer = $this->createCustomer('Ana', 'Blanc');
		$eCustomerCanceled = $this->createCustomer('Luc', 'Morel');

		$eOffer = $this->createOffer(self::COUNT);

		$html = $this->renderOfferPage($eOffer)[1];

		$this->assertEquals([[s("Abonnements")], [], TRUE], [$this->getTitles($html), $this->getListRows($html, 'pass-subscribers'), $this->readEmpty($html) !== NULL], 'témoin, sans abonné : la page le dit, sans liste ni pli');

		$ePass = $this->subscribe($eOffer, ['startAt' => NULL], $eCustomer);
		$ePassCanceled = $this->subscribe($eOffer, ['startAt' => NULL], $eCustomerCanceled);

		foreach($this->getDeliveries($ePass) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée');
		}

		$eDelivery = $this->getDeliveries($ePassCanceled)->first();

		$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : la première livrée');
		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePassCanceled['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $eDelivery['id']])), 'décor : résilié après elle');

		// Sans PassLib : la résiliation se date de l'horloge de MySQL, que celle du test ne déplace pas
		Pass::model()->update($ePassCanceled, ['canceledAt' => self::SUBSCRIBED.' 10:00:00']);

		$html = $this->renderOfferPage($eOffer)[1];

		$this->assertEquals([s("Abonnements"), s("Terminés et résiliés").' 2'], $this->getTitles($html), 'les deux dans leur pli');
		$this->assertTrue($this->readEmpty($html) !== NULL, 'et personne en cours');

		$this->assertEquals([
			['Ana BLANC', s("Terminé le {value}", '30/11/2026'), s("{value} à régler", \util\TextUi::money(20.0)), ''],
			['Luc MOREL', s("Résilié le {value}", '30/11/2026'), s("{value} à régler", \util\TextUi::money(10.0)), ''],
		], $this->getListRows($html, 'pass-subscribers-ended'), 'avec le jour de leur fin, et ce qu\'ils doivent');

		$this->assertFalse($this->findRendered($html, '.util-fold:has(.pass-subscribers-ended)')->classList->contains('util-fold-open'), 'le pli est fermé');

		$this->setClock('2029-12-02');

		$this->assertEquals(['Ana BLANC', 'Luc MOREL'], array_column($this->getListRows($this->renderOfferPage($eOffer)[1], 'pass-subscribers-ended'), 0), 'trois ans plus tard, les deux y sont encore');

	}

	/**
	 * Ce que disent les ventes de chaque offre dans l'onglet, au bureau et au téléphone, puis sur sa page, et l'interrupteur :
	 * l'état qu'il montre et celui qu'il envoie. La période passée l'emporte sur la cagnotte, l'archivage sur tout.
	 */
	public function testSales(): void {

		$this->setClock(self::SUBSCRIBED);
		$this->setContracts();

		$subscriber = $this->createCustomer('Ana', 'Blanc');

		$closed = ['startsEndAt' => '2026-12-08'];

		// Sans build() : les états que leurs gestes écrivent, chacun éprouvé par ses tests
		$cases = [
			'Panier en vente' => [[], []],
			'Carnet en vente' => [self::COUNT, []],
			'Panier fermé' => [[], ['sales' => Offer::CLOSED]],
			'Panier à la cagnotte' => [['paymentMode' => Offer::WALLET], []],
			'Panier fini' => [$closed, []],
			'Panier fini, fermé' => [$closed, ['sales' => Offer::CLOSED]],
			'Panier fini, à la cagnotte' => [$closed + ['paymentMode' => Offer::WALLET], []],
			'Panier archivé' => [[], ['status' => Offer::ARCHIVED]],
			'Panier archivé, fermé' => [[], ['status' => Offer::ARCHIVED, 'sales' => Offer::CLOSED]],
		];

		$offers = [];

		foreach($cases as $name => [$input, $properties]) {

			$offers[$name] = $this->createOffer(['name' => $name] + $input);

			// Une archivée sans abonné n'est plus dans la liste
			if(array_key_exists('status', $properties)) {
				$this->subscribe($offers[$name], ['startAt' => '2026-12-01'], $subscriber);
			}

			if($properties !== []) {
				Offer::model()->update($offers[$name], $properties);
			}

		}

		$this->setClock('2026-12-09');

		$open = [s("Ouvertes"), TRUE, Offer::CLOSED];
		$shut = [s("Fermées"), FALSE, Offer::OPEN];
		$ended = [s("Terminées"), NULL, NULL];
		$archived = [s("Archivée"), NULL, NULL];
		$wallet = [s("Sans vente en ligne"), NULL, NULL];

		$expected = [
			'Panier en vente' => [$open, $open, 'Ventes '.s("Ouvertes")],
			'Carnet en vente' => [$open, $open, 'Ventes '.s("Ouvertes")],
			'Panier fermé' => [$shut, $shut, 'Ventes '.s("Fermées")],
			'Panier à la cagnotte' => [$wallet, $wallet, $wallet[0]],
			'Panier fini' => [$ended, $ended, s("Ventes terminées")],
			'Panier fini, fermé' => [$ended, $ended, s("Ventes terminées")],
			'Panier fini, à la cagnotte' => [$ended, $ended, s("Ventes terminées")],
			'Panier archivé' => [$archived, NULL, $archived[0]],
			'Panier archivé, fermé' => [$archived, NULL, $archived[0]],
		];

		$html = $this->renderOffers();
		$phone = array_column(array_map(fn(array $card) => [$card[0][0], array_last($card[0])], $this->getPhoneRows($html, 'pass-offers-list')), 1, 0);

		foreach($offers as $name => $eOffer) {

			[$list, $record, $card] = $expected[$name];

			$row = array_find(iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-offers-list > .util-table-row'), FALSE), fn(\Dom\Element $row) => self::readElement($row->querySelector('b')) === $name);
			$row->querySelector('.util-table-stack-card-only')?->remove();

			$this->assertEquals($list, $this->readSales($row->children[3]->outerHTML), $name.', dans l\'onglet');
			$this->assertEquals($card, $phone[$name] ?? NULL, $name.', au téléphone');

			$item = $this->getRecordItems($this->renderOfferPage($eOffer)[1])['Ventes'] ?? NULL;

			$this->assertEquals($record, ($item === NULL) ? NULL : $this->readSales($item), $name.', sur sa page');

		}

		$this->runAsSeller(function() use($offers): void {

			foreach(['l\'onglet' => $this->renderOffers(), 'la page' => $this->renderOfferPage($offers['Panier en vente'])[1]] as $case => $html) {

				$switch = $this->findRendered($html, '.field-switch[post-id="'.$offers['Panier en vente']['id'].'"]');

				$this->assertEquals([TRUE, TRUE, FALSE], [
					$switch->classList->contains('field-switch-on'),
					$switch->hasAttribute('disabled'),
					$switch->hasAttribute('data-ajax'),
				], $case.', pour un salarié : l\'interrupteur dit l\'état et ne fait rien');

			}

		});

	}

	// Le mot, l'état de l'interrupteur et celui qu'il envoie, NULL sans interrupteur
	private function readSales(string $html): array {

		$switch = self::parseRendered($html)->querySelector('.field-switch');

		return [
			trim(str_replace('Ventes ', '', self::readRendered($html).' ')),
			$switch?->classList->contains('field-switch-on'),
			$switch?->getAttribute('post-sales'),
		];

	}

	/** La période où l'offre commence est passée : ses ventes le disent dans l'onglet et sur sa page, qui n'a plus qu'à être modifiée. */
	public function testClosedToSubscribers(): void {

		$this->setClock(self::SUBSCRIBED);
		$this->setContracts();

		$eOffer = $this->createOffer(['startsEndAt' => '2026-12-08']);

		$read = function() use($eOffer): array {

			[, $html, $template] = $this->renderOfferPage($eOffer);
			$htmlOffers = $this->renderOffers();

			return [
				self::parseRendered($template->mainTitle)->querySelector('.util-page-header-context')?->textContent,
				// Au bureau comme au téléphone, sans classe qui le cache à l'un des deux
				self::parseRendered($html)->querySelector('.util-discs a[href="'.PassUi::urlCreate($eOffer).'"]:not([class*="hide-"])') !== NULL,
				$this->readEmpty($html),
				str_contains($html, 'href="'.OfferUi::urlUpdate($eOffer).'"'),
				$this->readRecordItem($html, 'Ventes'),
				array_map(fn(int $cell) => $this->getListRows($htmlOffers, 'pass-offers-list')[0][$cell], [0, 3]),
				$this->getPhoneRows($htmlOffers, 'pass-offers-list')[0][2],
			];

		};

		$this->assertEquals([NULL, TRUE, [s("Ajouter un abonné"), s("Partager le lien d'abonnement")], TRUE, s("Ouvertes"), ['Panier du décor', s("Ouvertes")], [s("Ajouter un abonné")]], $read(), 'témoin : ouverte');

		$this->setClock('2026-12-09');

		$this->assertEquals([NULL, FALSE, [], TRUE, s("Terminées"), ['Panier du décor', s("Terminées").' '.s("Ventes terminées")], []], $read(), 'le lendemain de la période, sans geste dans le bloc vide ni au glissé');

	}

	public function testAddress(): void {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createOffer();

		$open = fn(string $offer): string => get_class($this->runOpen(fn() => $this->runPage('pass/index', '/ferme/{id}/abonnements/offre/{offer}', 'GET', ['id' => (string)$this->eStructure['id'], 'offer' => $offer])));

		$this->assertEquals(\ViewAction::class, $open((string)$eOffer['id']), 'témoin : l\'offre de la structure s\'ouvre');

		[, , $template] = $this->renderOfferPage($eOffer);

		$this->assertEquals([$eOffer['name'], OfferUi::urlTab($this->eStructure, 'offers')], [
			self::readElement($this->findRendered($template->mainTitle, 'h1')),
			$this->findRendered($template->mainTitle, '.util-page-header-back')->getAttribute('href'),
		], 'à son nom, et son retour ramène aux offres');

		foreach(['abc', (string)((int)Offer::model()->getValue(new \Sql('MAX(id)', 'int')) + 1000)] as $offer) {
			$this->assertEquals(\NotExistsAction::class, $open($offer), '« '.$offer.' » n\'est aucune offre');
		}

		// Sans OfferLib : une offre ne change jamais de structure, et seule compte ici celle que la page lit
		Offer::model()->update($eOffer, ['structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2])]);

		$this->assertEquals(\NotExpectedAction::class, $open((string)$eOffer['id']), 'celle d\'une autre structure se refuse sous cette adresse');

	}

	/** Une offre, puis trente, une sur deux à dates choisies : la première livraison que chacune propose encore se calcule. */
	public function testQueriesStable(): void {

		$this->setClock(self::SUBSCRIBED);

		$create = function(int $from, int $to): void {
			for($position = $from; $position <= $to; $position++) {
				$this->createOffer(['name' => 'Panier numéro '.$position] + (($position % 2 === 0) ? [] : [
					'deliveries' => 2,
					'frequency' => NULL,
					'weekday' => NULL,
					'dates' => ['2026-12-01', '2026-12-08'],
				]));
			}
		};

		$count = function(): array {

			// Une première fois sans compter : la page y remplit les caches qui durent d'une requête à l'autre
			$offers = count($this->getListRows($this->renderOffers(), 'pass-offers-list'));

			return [$offers, $this->countQueries($this->renderOffers(...))];

		};

		$create(1, 1);
		[$offers, $queries] = $count();

		$this->assertEquals(1, $offers, 'décor : une offre');

		$create(2, 30);
		[$offers, $queriesAfter] = $count();

		$this->assertEquals(30, $offers, 'décor : trente offres');
		$this->assertEquals($queries, $queriesAfter, 'autant de requêtes');

	}

	// Sans OfferLib : seul compte le statut que l'archivage laisse
	private function archive(Offer $eOffer): void {
		Offer::model()->update($eOffer, ['status' => Offer::ARCHIVED]);
	}

	// Les boutons du bloc d'une offre sans abonnement en cours, NULL quand la page ne l'a pas
	private function readEmpty(string $html): ?array {

		$block = self::parseRendered($html)->querySelector('.util-block-empty');

		if($block === NULL) {
			return NULL;
		}

		$this->assertEquals(s("Aucun abonnement en cours"), self::readElement($block->querySelector('h3')), 'le bloc est celui des abonnements');

		return array_map(self::readElement(...), iterator_to_array($block->querySelectorAll('.btn'), FALSE));

	}

	private function renderOffers(): string {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'offers'])[1];
	}

	// Les rangées de la page de l'offre, par leur libellé
	private function readRecord(Offer $eOffer): array {

		$html = $this->renderOfferPage($eOffer)[1];
		$labels = array_keys($this->getRecordItems($html));

		return array_combine($labels, array_map(fn(string $label) => $this->readRecordItem($html, $label), $labels));

	}

	private function getSubscriberUrls(string $html): array {
		return array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-subscribers .util-table-stack-action > a'), FALSE));
	}

	// Les titres des listes de la page, suivis de leur compte
	private function getTitles(string $html): array {
		return array_map(self::readElement(...), iterator_to_array(self::parseRendered($html)->querySelectorAll('.util-title h3'), FALSE));
	}

}
?>
