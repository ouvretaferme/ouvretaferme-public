<?php
namespace quotation;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';
require_once __DIR__.'/QuotableFixture.php';

/**
 * Une ferme renseigne ses prix : chaque champ dit au-dessus de lui quel prix il attend, les cotations déjà renseignées
 * viennent en tête, la feuille d'une cotation dit ses deux prix, et la barre du bas compte les champs.
 *
 * Décor : quatre cotations posées dans la transaction, de saison toute l'année, dont une périmée et une en pause. Le rendu
 * et le défilement se jugent dans Chrome, comme la place que `MainBasketBar.hold()` réserve sous la barre : elle se lit
 * sur une géométrie que Node n'a pas.
 *
 * Lancement : dev/test package=quotation file=SuggestionEntry
 */
class SuggestionEntryTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;
	use \util\ScreenNodeFixture;
	use \main\PhoneFixture;
	use QuotableFixture;

	const STRUCTURE = \structure\FixtureLib::F1;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	const PRICES = ['private' => 'Vente directe', 'pro' => 'Vente en magasin'];

	private Quotation $eQuotationFilled;
	private Quotation $eQuotationExpired;
	private Quotation $eQuotationEmpty;
	private Quotation $eQuotationPaused;

	protected function getTransactionModel(): \ModuleModel {
		return new QuotationModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->setUpQuotable(self::STRUCTURE);

		// Sans build() : il jugerait un consentement et une identité saisis, que le test fixe à des valeurs valides
		\structure\Structure::model()->update($this->eStructure, ['consentData' => TRUE, 'legalCountry' => new \user\Country(['id' => \user\UserSetting::FR]), 'legalPostcode' => '63000', 'siret' => '00000009900015']);

		$this->eQuotationEmpty = $this->createQuotationBase('zzTest aubergine', range(1, 12));
		$this->eQuotationFilled = $this->createQuotationBase('zzTest blette', range(1, 12));
		$this->eQuotationExpired = $this->createQuotationBase('zzTest épinard frisé', range(1, 12));
		$this->eQuotationPaused = $this->createQuotationBase('zzTest fenouil', range(1, 12));

		SuggestionLib::updateSectors($this->eStructure, ['sector' => [$this->getSectorBase(Sector::VEGETABLE)['id']]]);

		$this->createSuggestion($this->eQuotationFilled, Suggestion::PRIVATE, 2.5, '+10 day');
		$this->createSuggestion($this->eQuotationFilled, Suggestion::PRO, 1.4, '+10 day');
		$this->createSuggestion($this->eQuotationExpired, Suggestion::PRIVATE, 4.5, '-35 day');
		$this->createSuggestion($this->eQuotationPaused, Suggestion::PRIVATE, 3.0, '+10 day');

		PauseLib::setPaused($this->eStructure, $this->eQuotationPaused, TRUE);

	}

	public function tearDown(): void {

		parent::tearDown();

		// L'atelier posé par setUpQuotable() part avec la transaction, pas le cache de 24 h qui l'a lu, ni la mémoire du
		// processus où applyVat() a fait lire son assujettissement
		$this->forgetProductions($this->eStructure);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Les deux champs se ressemblent : sans son libellé, un prix de gros se tape dans la case de la vente directe. */
	public function testEachFieldIsNamedByItsPrice(): void {

		$document = $this->getPhoneDocument($this->renderEntry());

		$this->checkLabels($document, 'la saisie d\'une ferme');

		foreach([$this->eQuotationFilled, $this->eQuotationExpired, $this->eQuotationEmpty] as $eQuotation) {
			$this->assertEquals(['private', 'pro'], array_keys($this->getFields($document, $eQuotation)), $eQuotation['name'].' a ses deux champs');
		}

		$this->assertEquals([], $this->getFields($document, $this->eQuotationPaused), 'une cotation en pause n\'en a aucun');

		$fields = $this->getFields($document, $this->eQuotationFilled);

		$this->assertEquals(['2.5', '1.4'], [(string)(float)$fields['private']->getAttribute('value'), (string)(float)$fields['pro']->getAttribute('value')], 'chaque prix est dans son champ');

		$this->assertTrue(str_contains($this->getPhoneText($document->getElementById('quotation-entry-row-'.$this->eQuotationExpired['id'])), 'périmé il y a 5 semaines'), 'le prix périmé se dit sur son rang');

	}

	/** Sans TVA, un prix n'est ni hors taxes ni toutes taxes : l'écrire ferait chercher un second montant à déclarer. */
	public function testTaxBaseIsOnlyNamedUnderVat(): void {

		$expected = [
			[TRUE, ['Vente directe TTC', 'Vente en magasin HT']],
			[FALSE, ['Vente directe', 'Vente en magasin']],
		];

		foreach($expected as [$hasVat, $names]) {

			$this->applyVat($hasVat);

			$label = $hasVat ? 'assujettie' : 'non assujettie';
			$screen = $this->renderEntry();
			$document = $this->getPhoneDocument($screen);

			$this->assertEquals($names, array_values(array_map(
				fn(\Dom\Element $field) => $this->getPhoneText($document->querySelector('label[for="'.$field->id.'"]')),
				$this->getFields($document, $this->eQuotationFilled)
			)), $label.' : les libellés des deux champs');

			$sheet = $this->getServedDocument(new SuggestionUi()->getSheet($this->eStructure, SuggestionLib::getRefreshed($this->eStructure, $this->eQuotationFilled)));

			$this->assertEquals($names, array_map(fn(\Dom\Element $item) => $this->getPhoneText($item->firstElementChild), iterator_to_array($sheet->querySelectorAll('li'))), $label.' : ceux de la feuille');

			// La grille entière, têtes de colonne et unités du bureau comprises, un blanc à la place de chaque balise : « TTC »
			// s'y colle au mot de la cellule suivante
			$grid = strip_tags(str_replace('<', ' <', $this->getServedDocument($screen)->getElementById('quotation-entry')->innerHTML));

			$this->assertEquals($hasVat, preg_match('/\b(TTC|HT)\b/u', $grid) === 1, $label.' : TTC ou HT quelque part dans la grille');

		}

	}

	/** La réponse à une collecte et le tunnel ouvert à tous rendent la même grille (`ContributeUi::getPrices()`). */
	public function testEachFieldOfAContributionIsNamedByItsPrice(): void {

		$cQuotation = SuggestionLib::getByStructure($this->eStructure);

		foreach($cQuotation as $eQuotation) {
			$eQuotation['guardPrivate'] = NULL;
			$eQuotation['guardPro'] = NULL;
		}

		$this->checkLabels($this->getPhoneDocument(new ContributeUi()->getPrices($cQuotation, [], [])), 'le tunnel ouvert à tous');

	}

	public function testKnownQuotationsComeFirst(): void {

		$quotations = array_map(fn(\Dom\Element $row) => (int)substr($row->id, strlen('quotation-entry-row-')), iterator_to_array($this->getServedDocument($this->renderEntry())->querySelectorAll('.quotation-entry-row')));

		// Les cotations du référentiel de la base de dev se rangent parmi elles
		$this->assertEquals(
			[$this->eQuotationExpired['id'], $this->eQuotationFilled['id'], $this->eQuotationEmpty['id'], $this->eQuotationPaused['id']],
			array_values(array_intersect($quotations, [$this->eQuotationExpired['id'], $this->eQuotationFilled['id'], $this->eQuotationEmpty['id'], $this->eQuotationPaused['id']])),
			'la périmée, la renseignée, puis celle qui n\'a rien et celle en pause'
		);

		$this->assertEquals(count($quotations), count(array_unique($quotations)), 'aucune cotation deux fois');

	}

	/** Un prix change peu d'une fois sur l'autre : périmé, il reste dans son champ, où le confirmer suffit. */
	public function testExpiredPriceStaysInItsField(): void {

		$this->assertEquals(['4.5', ''], $this->getValues($this->eQuotationExpired), 'la vente directe seule');

		$this->createSuggestion($this->eQuotationExpired, Suggestion::PRO, 3.2, '-35 day');

		$this->assertEquals(['4.5', '3.2'], $this->getValues($this->eQuotationExpired), 'les deux circuits');

	}

	/** Une structure qui a vidé un prix ne le transmet plus : la page suivante ne le remet pas dans son champ. */
	public function testEmptiedPriceDoesNotComeBack(): void {

		$this->confirmEntry([
			$this->eQuotationFilled['id'].'_private' => '',
			$this->eQuotationEmpty['id'].'_private' => '3.1',
			$this->eQuotationEmpty['id'].'_pro' => '2.1',
		]);

		$this->assertEquals([['', '1.4'], ['3.1', '2.1']], [$this->getValues($this->eQuotationFilled), $this->getValues($this->eQuotationEmpty)], 'le prix vidé, et ceux que la page a envoyés avec lui');

	}

	/** Le champ s'ouvre sur l'ancien montant : vidé puis confirmé, il se remplirait à nouveau si le prix n'était pas clos. */
	public function testEmptiedExpiredPriceDoesNotComeBack(): void {

		$eQuotationOther = $this->createQuotationBase('zzTest gesse', range(1, 12));

		$this->createSuggestion($this->eQuotationExpired, Suggestion::PRO, 3.2, '-35 day');
		$this->createSuggestion($eQuotationOther, Suggestion::PRIVATE, 5.2, '-35 day');

		$expired = $this->getHistory($this->eQuotationExpired);

		// Sans les autres prix périmés, que la page enverrait avec leur montant et qui repartiraient du jour
		$this->replayEntry('doUpdatePrices', $this->eQuotationExpired, ['price' => [
			$this->eQuotationExpired['id'].'_private' => '',
			$this->eQuotationEmpty['id'].'_private' => '3.1',
			$this->eQuotationEmpty['id'].'_pro' => '2.1',
		]]);

		$this->assertEquals(['', '3.2'], $this->getValues($this->eQuotationExpired), 'le prix vidé seul quitte son champ');
		$this->assertEquals(['5.2', ''], $this->getValues($eQuotationOther), 'celui d\'une autre cotation y reste');
		$this->assertEquals($expired, $this->getHistory($this->eQuotationExpired), 'aucune date de validité ne bouge');

		$cQuotation = SuggestionLib::getByStructure($this->eStructure);

		$this->assertEquals(
			[NULL, 'expired', 'expired'],
			[
				$cQuotation[$this->eQuotationExpired['id']]['statePrivate']['state'] ?? NULL,
				$cQuotation[$this->eQuotationExpired['id']]['statePro']['state'] ?? NULL,
				$cQuotation[$eQuotationOther['id']]['statePrivate']['state'] ?? NULL,
			],
			'la mention part avec le prix vidé, et avec lui seul'
		);

	}

	/**
	 * Confirmé, un prix périmé cède la place à un prix du jour, que l'effacer supprime au lieu de le clore : le périmé
	 * redeviendrait le dernier de sa case, et la confirmation suivante le transmettrait.
	 */
	public function testPriceEmptiedTheSameDayDoesNotUncoverTheExpiredOne(): void {

		$this->createSuggestion($this->eQuotationEmpty, Suggestion::PRIVATE, 3.1, '+10 day');
		$this->createSuggestion($this->eQuotationEmpty, Suggestion::PRO, 2.1, '+10 day');

		foreach(['confirmé tel quel' => 4.5, 'changé puis confirmé' => 4.6] as $label => $price) {

			$eQuotation = $this->createQuotationBase('zzTest gesse, prix '.$label, range(1, 12));

			$this->createSuggestion($eQuotation, Suggestion::PRIVATE, 4.5, '-35 day');

			$expired = $this->getHistory($eQuotation);

			$this->confirmEntry([$eQuotation['id'].'_private' => (string)$price]);

			$this->assertEquals([...$expired, [Suggestion::PRIVATE, $price, \Clock::date(), SuggestionLib::getValidUntil()]], $this->getHistory($eQuotation), $label.' : un prix part du jour');

			$this->checkEmptied($eQuotation, $expired, $label);

		}

	}

	/** Allumer le suivi ouvre un prix du jour sans passer par la confirmation : coupé puis effacé, même suite. */
	public function testTrackedPriceEmptiedTheSameDayDoesNotUncoverTheExpiredOne(): void {

		$this->createSuggestion($this->eQuotationEmpty, Suggestion::PRIVATE, 3.1, '+10 day');
		$this->createSuggestion($this->eQuotationEmpty, Suggestion::PRO, 2.1, '+10 day');

		ProductLib::create(new Product([
			'structure' => $this->eStructure,
			'product' => $this->getProduct(),
			'quotation' => $this->eQuotationExpired,
			'status' => Product::ACCEPTED,
		]));

		$expired = $this->getHistory($this->eQuotationExpired);

		$this->replayEntry('doUpdateTracking', $this->eQuotationExpired, ['tracked' => '1']);
		$this->replayEntry('doUpdateTracking', $this->eQuotationExpired, ['tracked' => '0']);

		$this->assertEquals(['2.7', '1.9'], $this->getValues($this->eQuotationExpired), 'le suivi coupé, ses prix restent');

		$this->checkEmptied($this->eQuotationExpired, $expired, 'suivi allumé puis coupé');

	}

	/** Confirmer un prix périmé en ouvre un autre : prolonger l'ancien le rendrait valable les semaines où il ne l'était plus. */
	public function testConfirmingAnExpiredPriceOpensANewOne(): void {

		$this->createSuggestion($this->eQuotationExpired, Suggestion::PRO, 3.2, '-35 day');

		$expired = $this->getHistory($this->eQuotationExpired);
		$until = SuggestionLib::getValidUntil();

		$this->confirmEntry();

		$this->assertEquals([
			...$expired,
			[Suggestion::PRIVATE, 4.5, \Clock::date(), $until],
			[Suggestion::PRO, 3.2, \Clock::date(), $until],
		], $this->getHistory($this->eQuotationExpired), 'les deux prix périmés gardent leurs dates, deux prix neufs partent du jour');

	}

	/**
	 * Au téléphone, deux prix périmés du même jour le disent une fois, à côté du nom, quels que soient leurs montants ; au
	 * bureau, chacun sous son champ.
	 */
	public function testExpiredTogetherIsSaidOnceOnAPhone(): void {

		$expired = "périmé il\u{a0}y\u{a0}a\u{a0}5\u{a0}semaines";

		$this->assertEquals(['phone' => ['', $expired, ''], 'desktop' => ['', $expired, '']], $this->getExpired(), 'un seul prix périmé, sous son champ');

		$this->createSuggestion($this->eQuotationExpired, Suggestion::PRO, 3.2, '-35 day');

		$this->assertEquals(['phone' => [$expired, '', ''], 'desktop' => ['', $expired, $expired]], $this->getExpired(), 'les deux, périmés le même jour');

		$this->createSuggestion($this->eQuotationExpired, Suggestion::PRO, 3.2, '-3 day');

		$prices = ['', $expired, "périmé il\u{a0}y\u{a0}a\u{a0}3\u{a0}jours"];

		$this->assertEquals(['phone' => $prices, 'desktop' => $prices], $this->getExpired(), 'les deux, périmés deux jours différents : chacun sous son champ');

	}

	/** À côté du nom, un point sépare l'unité de la mention, et il passe à la ligne avec elle. */
	public function testExpiredIsSeparatedFromTheUnit(): void {

		$getName = fn(\Dom\HTMLDocument $document) => trim($document->getElementById('quotation-entry-row-'.$this->eQuotationExpired['id'])->firstElementChild->textContent);

		$this->assertEquals('zzTest épinard frisé par kg', $getName($this->getPhoneDocument($this->renderKnown())), 'un seul prix périmé, dit sous son champ');

		$this->createSuggestion($this->eQuotationExpired, Suggestion::PRO, 3.2, '-35 day');

		$form = $this->renderKnown();

		$this->assertEquals("zzTest épinard frisé par kg ·\u{a0}périmé il\u{a0}y\u{a0}a\u{a0}5\u{a0}semaines", $getName($this->getPhoneDocument($form)), 'les deux, au téléphone');
		$this->assertEquals('zzTest épinard frisé par kg', $getName($this->getDesktopDocument($form)), 'les deux, au bureau');

	}

	/** Après un nom long, la mention passe à la ligne : « il y a 12 mois » y va d'un bloc, quelle que soit son unité. */
	public function testDelayIsNeverSplit(): void {

		// De la plus ancienne à la plus récente : la ligne lit la dernière
		$delays = [
			'-360 day' => "12\u{a0}mois",
			'-35 day' => "5\u{a0}semaines",
			'-3 day' => "3\u{a0}jours",
		];

		foreach($delays as $end => $delay) {

			$this->createSuggestion($this->eQuotationExpired, Suggestion::PRO, 3.2, $end);

			$this->assertEquals("périmé il\u{a0}y\u{a0}a\u{a0}".$delay, $this->getExpired()['desktop'][2], 'fini à '.$end);

		}

	}

	/** Sous suivi automatique, le champ porte le prix des produits : un prix périmé n'y demande aucun geste. */
	public function testTrackedQuotationIsNotExpired(): void {

		$quotation = fn(int $id, bool $tracked, bool $trackable, ?string $state) => new Quotation([
			'id' => $id,
			'tracked' => $tracked,
			'trackable' => $trackable,
			'paused' => FALSE,
			'eQuotationSuggestionPrivate' => new Suggestion(),
			'eQuotationSuggestionPro' => new Suggestion(),
			'statePrivate' => NULL,
			'statePro' => ($state === NULL) ? NULL : ['state' => $state],
		]);

		$cQuotation = new \Collection();

		foreach([[1, TRUE, TRUE, 'expired'], [2, FALSE, TRUE, 'proposed'], [3, FALSE, TRUE, 'expired'], [4, TRUE, FALSE, 'expired'], [5, FALSE, FALSE, NULL]] as [$id, $tracked, $trackable, $state]) {
			$cQuotation[$id] = $quotation($id, $tracked, $trackable, $state);
		}

		$this->assertEquals([3, 4, 1], SuggestionLib::getKnown($cQuotation)->getIds(), 'les périmées, suivi sans produit compris, puis la suivie ; ni la proposition ni la vide');
		$this->assertEquals([1, 2, 3, 4, 5], $cQuotation->getIds(), 'la liste reçue reste entière');

	}

	/** Sous suivi automatique, le prix périmé remis dans le champ passerait pour celui que les produits donnent. */
	public function testTrackedFieldHoldsTheProductPrice(): void {

		ProductLib::create(new Product([
			'structure' => $this->eStructure,
			'product' => $this->getProduct(),
			'quotation' => $this->eQuotationExpired,
			'status' => Product::ACCEPTED,
		]));

		$this->assertEquals(['4.5', ''], $this->getValues($this->eQuotationExpired), 'sans suivi, le prix périmé');

		TrackingLib::setTracked($this->eStructure, $this->eQuotationExpired, TRUE);

		$this->assertEquals(['2.7', '1.9'], $this->getValues($this->eQuotationExpired), 'sous suivi, ceux du produit');

		$this->confirmEntry([
			$this->eQuotationExpired['id'].'_private' => '',
			$this->eQuotationExpired['id'].'_pro' => '',
			$this->eQuotationEmpty['id'].'_private' => '3.1',
			$this->eQuotationEmpty['id'].'_pro' => '2.1',
		]);

		TrackingLib::setTracked($this->eStructure, $this->eQuotationExpired, FALSE);

		$this->assertEquals(['4.5', ''], $this->getValues($this->eQuotationExpired), 'vider le prix du produit ne retire pas le prix périmé, que le champ ne montrait pas');

	}

	public function testSheetSaysBothPrices(): void {

		// Le tiret d'une valeur absente (`\util\TextUi::none()`)
		$none = "\u{2014}";

		$sheets = [
			[$this->eQuotationFilled, [['Vente directe TTC', '2,50 € / kg valable 10 jours'], ['Vente en magasin HT', '1,40 € / kg valable 10 jours']], TRUE],
			[$this->eQuotationExpired, [['Vente directe TTC', '4,50 € / kg périmé il y a 5 semaines'], ['Vente en magasin HT', $none]], TRUE],
			[$this->eQuotationPaused, [['Vente directe TTC', '3,00 € / kg valable 10 jours'], ['Vente en magasin HT', $none]], FALSE],
		];

		foreach($sheets as [$eQuotation, $expected, $isPausable]) {

			$thrown = $this->replayEntry('updateProducts', $eQuotation);

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
			$panel = new SuggestionUi()->updateProducts($data->e, $data->eQuotation, $data->cProduct, $data->cUnit, $data->cPlant);

			$items = array_map(
				fn(\Dom\Element $item) => array_map(fn(\Dom\Element $part) => str_replace(["\u{a0}", "\u{202f}"], ' ', $this->getPhoneText($part)), iterator_to_array($item->children)),
				iterator_to_array($this->getServedDocument($panel->body)->querySelectorAll('#quotation-sheet li'))
			);

			$this->assertEquals($expected, $items, $eQuotation['name'].' : ses deux prix, chacun sous son nom, sans suivi faute de produit');

			$this->assertEquals($isPausable, str_contains($panel->body, 'QuotationSuggestion.updatePause(this, '.$this->eStructure['id'].', '.$eQuotation['id'].', true)'), $eQuotation['name'].' : la pause se propose tant qu\'elle n\'est pas posée');

		}

	}

	/**
	 * L'interrupteur est sur la ligne et dans la feuille : le geste fait dans l'une se lit dans l'autre. Basculé deux fois
	 * avant la réponse, il n'envoie qu'une demande.
	 */
	public function testTrackingIsRewrittenOnTheRowAndTheSheet(): void {

		ProductLib::create(new Product([
			'structure' => $this->eStructure,
			'product' => $this->getProduct(),
			'quotation' => $this->eQuotationFilled,
			'status' => Product::ACCEPTED,
		]));

		$eQuotation = SuggestionLib::getRefreshed($this->eStructure, $this->eQuotationFilled);
		$ui = new SuggestionUi();

		$screen = '<div>'.$ui->getRowRefreshed($this->eStructure, $eQuotation).$ui->getSheet($this->eStructure, $eQuotation).'</div>';

		$thrown = $this->replayEntry('doUpdateTracking', $this->eQuotationFilled, ['tracked' => '1']);

		$answer = $this->getScreenAnswer('quotation/suggestion', 'doUpdateTracking', (array)new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown));

		$this->assertEquals([
			['0', '0', "valable 10\u{a0}jours"],
			['/quotation/suggestion:doUpdateTracking'],
			'LOCK_FAILED',
			['1', '1', "d'après votre produit"],
		], $this->playEntry(['entry' => $screen], ['tracked' => $answer], '
			open(screens.entry);
			const read = () => [...["#quotation-entry-row-'.$eQuotation['id'].'", "#quotation-sheet"].map(selector => get(selector +" [name^=\"tracked\"]").value), get("#quotation-sheet .util-annotation").textContent];
			const before = read();
			const field = get("#quotation-sheet [name^=\"tracked\"]");
			const toggle = value => {
				field.value = value;
				QuotationSuggestion.updateTracking(field, '.$this->eStructure['id'].', '.$eQuotation['id'].', false);
			};
			toggle("1");
			let refused = null;
			try { toggle("0"); } catch(error) { refused = error; }
			await answer(0, answers.tracked);
			await wait(0);
			return [before, requests.map(({url}) => url), refused, read()];
		'), 'le suivi, sur la ligne puis dans la feuille, et le prix que la feuille annonce ; la seconde bascule attend la réponse à la première');

	}

	/** La feuille d'une cotation mise en pause proposerait encore de rattacher ses produits. */
	public function testPauseClosesTheSheet(): void {

		$thrown = $this->replayEntry('doUpdatePause', $this->eQuotationFilled, ['paused' => '1']);

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$this->assertTrue($data->eQuotation['paused'], 'la cotation est en pause');

		$answer = $this->getScreenAnswer('quotation/suggestion', 'doUpdatePause', (array)$data);
		$panel = new SuggestionUi()->updateProducts($this->eStructure, $data->eQuotation, new \Collection(), new \Collection(), new \Collection());

		$this->assertTrue(str_contains(json_encode($answer), json_encode(['closePanel', ['#'.$panel->id]])), 'la réponse ferme sa feuille');

	}

	/** Le compte du bas suit ce qui est tapé : un prix périmé est un prix rempli, et il n'est plus périmé une fois changé. */
	public function testBarCountsTheFields(): void {

		$this->createSuggestion($this->eQuotationExpired, Suggestion::PRO, 3.2, '-35 day');

		$this->assertEquals([
			['4 prix remplis', 'dont 2 périmés', FALSE],
			['4 prix remplis', 'dont 1 périmé', FALSE],
			['3 prix remplis', 'dont 0 périmé', TRUE],
			['3 prix remplis', 'dont 1 périmé', FALSE],
			['1 prix rempli', 'dont 1 périmé', FALSE],
		], $this->playEntry(['entry' => $this->renderKnown()], [], '
			open(screens.entry);
			const read = () => [get("[data-count=\"filled\"]").textContent, get("[data-count=\"expired\"]").textContent, get("[data-count=\"expired\"]").classList.contains("hide")];
			const states = [read()];
			type(get("[name=\"price['.$this->eQuotationExpired['id'].'_private]\"]"), "4.6");
			states.push(read());
			type(get("[name=\"price['.$this->eQuotationExpired['id'].'_pro]\"]"), "");
			states.push(read());
			type(get("[name=\"price['.$this->eQuotationExpired['id'].'_private]\"]"), "4.50");
			states.push(read());
			type(get("[name=\"price['.$this->eQuotationFilled['id'].'_private]\"]"), "");
			type(get("[name=\"price['.$this->eQuotationFilled['id'].'_pro]\"]"), "");
			states.push(read());
			return states;
		'), 'au chargement, un prix périmé changé, l\'autre vidé, le premier remis à son montant, puis les deux prix en cours vidés');

	}

	/**
	 * Un prix refusé dont la ligne reste masquée par la recherche ne se corrigerait pas : confirmer la vide. Et le champ
	 * qui masque des lignes reste à l'écran sur un téléphone tourné, dont la largeur est celle du bureau.
	 */
	public function testSearchKeepsTheNamesAndClearsOnConfirm(): void {

		$all = [['1', [$this->eQuotationExpired['id']]], ['1', [$this->eQuotationFilled['id']]]];

		$this->assertEquals([
			'open' => [$all, TRUE, FALSE],
			'accents' => [[['1', [$this->eQuotationExpired['id']]], NULL], TRUE, TRUE],
			'words' => [[['1', [$this->eQuotationExpired['id']]], NULL], TRUE, TRUE],
			'none' => [[NULL, NULL], FALSE, TRUE],
			'cleared' => [$all, TRUE, FALSE],
			'confirm' => [$all, TRUE, FALSE],
			'field' => '',
			'sent' => [],
		], $this->playEntry(['entry' => $this->renderKnown(split: TRUE)], [], '
			open(screens.entry);
			const read = () => [[...document.querySelectorAll(".quotation-sector")].map(group => group.classList.contains("hide") ? null : [
				group.querySelector(".util-counter").textContent,
				[...group.querySelectorAll(".quotation-entry-row")].filter(row => row.classList.contains("hide") === false).map(row => Number(row.id.replace("quotation-entry-row-", "")))
			]), get("#quotation-none").classList.contains("hide"), get("#quotation-finder").classList.contains("hide-md-up") === false];
			const field = get("#quotation-search");
			const states = {open: read()};
			type(field, "EPIN");
			states.accents = read();
			type(field, "frise epinard");
			states.words = read();
			type(field, "zzz");
			states.none = read();
			type(field, "");
			states.cleared = read();
			type(field, "zzz");
			run(get("#quotation-confirm"), get("#quotation-confirm").getAttribute("onclick"));
			states.confirm = read();
			states.field = field.value;
			states.sent = requests;
			return states;
		'), 'les lignes gardées, le message, et la recherche au bureau : accents et casse ignorés, mots dans le désordre, rien trouvé, vidée, puis la confirmation');

	}

	/** Chaque champ de prix a un libellé et un seul, que le téléphone montre, et qui nomme le prix que le champ envoie. */
	private function checkLabels(\Dom\HTMLDocument $document, string $label): void {

		$fields = $document->querySelectorAll('input[name^="price["]');

		$this->assertTrue($fields->length > 0, $label.' : des champs');

		$unnamed = [];

		foreach($fields as $field) {

			preg_match('/^price\[\d+_(\w+)\]$/', $field->getAttribute('name'), $matches);

			$labels = array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('label[for="'.$field->id.'"]')));

			if($field->id === '' or count($labels) !== 1 or str_starts_with($labels[0], self::PRICES[$matches[1]]) === FALSE) {
				$unnamed[$field->getAttribute('name')] = $labels;
			}

		}

		$this->assertEquals([], $unnamed, $label.' : les champs sans le libellé de leur prix');

	}

	/**
	 * Le texte brut, `getPhoneText()` rendant une espace insécable comme une autre.
	 *
	 * @return array<string, string[]> Ce que la ligne périmée en dit à côté du nom, puis sous chaque champ, par largeur
	 */
	private function getExpired(): array {

		$form = $this->renderKnown();

		return array_map(fn(\Dom\HTMLDocument $document) => array_map(
			fn(\Dom\Element $cell) => $cell->querySelector('.quotation-price-expired')->textContent ?? '',
			iterator_to_array($document->querySelectorAll('#quotation-entry-row-'.$this->eQuotationExpired['id'].' :is(.quotation-entry-name, .quotation-price)'))
		), ['phone' => $this->getPhoneDocument($form), 'desktop' => $this->getDesktopDocument($form)]);

	}

	/** @return array<string, \Dom\Element> Les champs d'une cotation, par prix */
	private function getFields(\Dom\HTMLDocument $document, Quotation $eQuotation): array {

		$fields = [];

		foreach(array_keys(self::PRICES) as $type) {

			$field = $document->querySelector('[name="price['.$eQuotation['id'].'_'.$type.']"]');

			if($field !== NULL) {
				$fields[$type] = $field;
			}

		}

		return $fields;

	}

	/** @return string[] Ce que la page met dans les deux champs d'une cotation, vente directe puis vente en magasin */
	private function getValues(Quotation $eQuotation): array {

		return array_values(array_map(
			fn(\Dom\Element $field) => ($field->getAttribute('value') ?? '') === '' ? '' : (string)(float)$field->getAttribute('value'),
			$this->getFields($this->getServedDocument($this->renderEntry()), $eQuotation)
		));

	}

	/** Envoie la page telle qu'elle s'ouvre, `$prices` retapés. */
	private function confirmEntry(array $prices = []): void {

		$posted = [];

		foreach($this->getServedDocument($this->renderEntry())->querySelectorAll('input[name^="price["]') as $field) {
			$posted[substr($field->getAttribute('name'), strlen('price['), -1)] = $field->getAttribute('value') ?? '';
		}

		$this->replayEntry('doUpdatePrices', $this->eQuotationExpired, ['price' => $prices + $posted]);

	}

	/** Vide les deux champs d'une cotation et confirme, puis confirme la page rouverte : il ne reste que `$history`. */
	private function checkEmptied(Quotation $eQuotation, array $history, string $label): void {

		$this->confirmEntry([$eQuotation['id'].'_private' => '', $eQuotation['id'].'_pro' => '']);

		$this->assertEquals(['', ''], $this->getValues($eQuotation), $label.', effacé le jour même : les champs s\'ouvrent vides');

		$this->confirmEntry();

		$this->assertEquals($history, $this->getHistory($eQuotation), $label.', effacé le jour même : confirmer encore ne renvoie rien');

	}

	/** @return array[] Les prix d'une cotation, du plus ancien au plus récent : circuit, montant, début et fin */
	private function getHistory(Quotation $eQuotation): array {

		$cSuggestion = Suggestion::model()
			->select(['type', 'price', 'startsAt', 'endsAt'])
			->whereStructure($this->eStructure)
			->whereQuotation($eQuotation)
			->sort(['id' => SORT_ASC])
			->getCollection();

		return $cSuggestion->makeArray(fn(Suggestion $eSuggestion) => [$eSuggestion['type'], (float)$eSuggestion['price'], $eSuggestion['startsAt'], $eSuggestion['endsAt']]);

	}

	/** La page telle que la ferme l'ouvre. */
	private function renderEntry(): string {

		$thrown = $this->replayPage('quotation/suggestion', '/ferme/{id}/releves-de-prix', 'GET', \user\UserLib::getByEmail(self::EMAIL_ADMIN), ['id' => (string)$this->eStructure['id']]);

		$this->assertTrue($thrown instanceof \ViewAction, 'la page de saisie : '.$this->describeThrown($thrown));

		return $this->renderReplayed($thrown, 'quotation/suggestion', '/ferme/{id}/releves-de-prix');

	}

	/** Le formulaire de deux cotations, la périmée en tête, ou chacune dans son groupe sous `$split`. */
	private function renderKnown(bool $split = FALSE): string {

		$cQuotation = SuggestionLib::getByStructure($this->eStructure)->find(fn(Quotation $eQuotation) => ($eQuotation->is($this->eQuotationFilled) or $eQuotation->is($this->eQuotationExpired)));
		TrackingLib::addTracked($cQuotation, $this->eStructure);

		$cQuotationKnown = SuggestionLib::getKnown($cQuotation);

		if($split) {
			$cQuotationKnown = $cQuotationKnown->find(fn(Quotation $eQuotation) => $eQuotation->is($this->eQuotationExpired));
		}

		return '<div>'.new SuggestionUi()->getForm($this->eStructure, $cQuotation, $cQuotationKnown, SuggestionLib::getConfiguration($this->eStructure)).'</div>';

	}

	private function playEntry(array $screens, array $answers, string $scenario): ?array {

		return $this->playScreen(['main/main/static/js/basketBar.js', 'commercialisation/quotation/static/js/suggestion.js'], $screens, $answers, '
			const QuotationSuggestion = vm.runInContext("QuotationSuggestion", context);
			'.$scenario.'
		');

	}

	private function replayEntry(string $name, Quotation $eQuotation, ?array $post = NULL): \Throwable {

		$thrown = $this->replayPage('quotation/suggestion', $name, ($post === NULL) ? 'GET' : 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), ($post ?? []) + [
			'id' => (string)$this->eStructure['id'],
			'quotation' => (string)$eQuotation['id'],
		]);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception($name.' : '.$this->describeThrown($thrown));
		}

		return $thrown;

	}

	private function applyVat(bool $hasVat): void {

		// Sans build() : l'assujettissement se choisit dans la configuration, à une date d'effet que la saisie ne lit pas
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	private function createSuggestion(Quotation $eQuotation, string $type, float $price, string $end): void {

		$startsAt = \Clock::now()->modify($end)->modify('-60 day')->format('Y-m-d');

		// Sans build() : il refuserait une fin passée, que le test veut pour un prix périmé
		SuggestionLib::create(new Suggestion([
			'structure' => $this->eStructure,
			'quotation' => $eQuotation,
			'type' => $type,
			'startsAt' => $startsAt,
			'endsAt' => \Clock::now()->modify($end)->format('Y-m-d'),
			'price' => $price,
			// Un prix écrit après sa fin se lirait clos par une correction, pas périmé (`isClosedByCorrection()`)
			'updatedAt' => $startsAt.' 08:00:00',
		]));

	}

}
?>
