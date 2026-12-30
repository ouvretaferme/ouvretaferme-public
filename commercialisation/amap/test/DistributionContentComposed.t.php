<?php
namespace amap;

/**
 * Le contenu d'une date pour une formule dont le produit est composé : la composition valable ce
 * jour-là en tient lieu, et le producteur n'a rien à écrire.
 *
 * 1. le pli compte la date à annoncer tant que la composition manque, le texte d'une formule composée
 *    n'y comptant pas, et annoncée dès qu'elle couvre la date ; il porte ce texte tant que les adhérents le
 *    lisent, pas quand la composition le remplace ;
 * 2. le panneau ne garde de brouillon que pour la formule simple, et pose sur le produit composé la
 *    composition de la date de livraison, pas celle du jour ;
 * 3. un contenu posté pour une formule composée fait refuser tout le geste, sans rien écrire ;
 * 4. l'adhérent lit la composition publique à la place du texte, rien d'une composition cachée, et
 *    le texte écrit seulement sur une date sans composition ;
 * 5. la feuille porte la composition, même cachée, et la formule composée sans composition reste une
 *    ligne à lire, quand la formule simple sans contenu n'en a pas ;
 * 6. une composition close avant la date, ou sans ligne, ne la couvre pas ;
 * 7. le producteur cache les quantités d'une date, de cette date seule, et d'une date qu'il tient ;
 * 8. l'adhérent lit alors les ingrédients sans quantités sur sa carte, quand le choix est celui de son
 *    producteur à sa date ;
 * 9. le détail de sa commande de cette date les tait aussi, pas celui d'une autre date ni d'un autre
 *    producteur.
 * 10. la composition s'ajoute à la date de la distribution, depuis le pli comme depuis le panneau, et
 *     une date déjà couverte n'en propose pas ;
 * 11. à la structure qui n'a pas répondu à la question de la TVA, les deux liens ouvrent l'écran du
 *     produit : le formulaire de composition la refuserait ;
 * 12. un produit composé vendu dans deux contrats n'attend qu'une composition, que le pli propose ;
 * 13. la composition enregistrée ramène à la distribution d'où le producteur est parti, avec son message,
 *     et à l'écran du produit sans origine ou quand cette origine n'est pas l'une de ses livraisons de
 *     ce produit ; un produit vendu dans deux contrats ramène à celui d'où le producteur est parti ;
 * 14. l'origine et son contrat passent du lien au formulaire, et du formulaire aux liens de « Repartir de » ;
 * 15. le producteur qui n'a aucun produit avec quoi composer son panier écrit son contenu, que l'adhérent et la
 *     feuille lisent, et la date n'est plus à annoncer ;
 * 16. dès qu'un produit peut entrer dans le panier, ou qu'une composition couvre la date, le contenu ne s'écrit
 *     plus ; un produit que le panier ne peut pas prendre n'y change rien ;
 * 17. un tel contenu se reprend d'une date à l'autre ;
 * 18. un produit composé de deux contrats se lit une fois dans le panneau et sur la feuille, sans nom de contrat,
 *     et deux fois, sous le nom de chacun, quand leurs textes diffèrent ;
 * 19. un contrat archivé avant sa fin attend encore la composition d'un panier qu'il doit, et de lui seul ;
 * 20. l'unité saisie par la structure se lit telle qu'elle l'a écrite, « p'tit pot », dans les produits du contrat
 *     et sur la feuille.
 *
 * Décor : `CompositeFixtureTest`. La saison part dans trente jours et la composition vaut à partir de
 * la deuxième date : la première n'en a aucune, et aujourd'hui non plus.
 *
 * Lancement : dev/test package=amap file=DistributionContentComposed
 */
class DistributionContentComposedTest extends CompositeFixtureTest {

	public function testTheDateWaitsForTheCompositionNotForItsText(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eContractProduct = $this->contractProduct($eContract, $eProduct);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);

		[$eDistributionFirst, $eDistributionSecond] = [$this->nth($cDistribution, 0), $this->nth($cDistribution, 1)];

		$eDistributionRead = $this->held($eProducer, $eDistributionFirst);

		$this->assertEquals([$eProductComposite['id']], $eDistributionRead['cProductWithoutComposition']->getKeys(), 'la première date ne dit pas le produit composé sans composition');
		$this->assertEquals(1, $eDistributionRead['contentUnwritten'], 'la formule simple sans contenu ne compte pas');
		$this->assertTrue($eDistributionRead['contentWritable'], 'la date d\'une formule simple n\'a rien à écrire');

		$this->writeDirectly($eDistributionFirst, $eContractProductComposite, 'Carottes et poireaux');

		$this->executePage('amap/index:doContent', $this->input($eProducer, $eDistributionFirst, [
			$eContractProduct['id'] => '1 kg de pommes'
		]));

		$eDistributionRead = $this->held($eProducer, $eDistributionFirst);

		$this->assertEquals(0, $eDistributionRead['contentUnwritten'], 'la formule simple écrite compte encore');
		$this->assertEquals(DistributionContent::TO_ANNOUNCE, $eDistributionRead['contentState'], 'le texte d\'une formule composée tient lieu de composition');
		$this->assertEquals(1, $eDistributionRead['contentWritten'], 'une formule composée sans composition compte comme écrite');

		$deck = $this->deckHtml($eProducer, $eDistributionFirst);

		$this->assertTrue(str_contains($deck, 'Carottes et poireaux') and str_contains($deck, '1 kg de pommes'), 'le pli tait un texte que les adhérents lisent : '.$this->flatten($deck));
		$this->assertTrue(str_contains($deck, 'Ajouter la composition') and str_contains($deck, '>Modifier</a>') and str_contains($deck, 'Écrire le contenu') === FALSE, 'le pli n\'offre pas la composition qui manque à côté du texte à modifier : '.$this->flatten($deck));

		$this->writeDirectly($eDistributionSecond, $eContractProductComposite, 'Carottes et panais');

		$this->assertFalse(str_contains($this->deckHtml($eProducer, $eDistributionSecond), 'Carottes et panais'), 'le pli porte un texte que la composition remplace');

		$eDistributionRead = $this->held($eProducer, $eDistributionSecond);

		$this->assertTrue($eDistributionRead['cProductWithoutComposition']->empty(), 'la composition de la deuxième date n\'est pas lue');
		$this->assertEquals(DistributionContent::TO_ANNOUNCE, $eDistributionRead['contentState'], 'la formule simple sans contenu ne laisse pas la date à annoncer');

		$this->executePage('amap/index:doContent', $this->input($eProducer, $eDistributionSecond, [
			$eContractProduct['id'] => '2 kg de pommes'
		]));

		$this->assertEquals(DistributionContent::ANNOUNCED, $this->held($eProducer, $eDistributionSecond)['contentState'], 'la composition ne fait pas annoncer la date');

		// Toutes les formules composées : rien n'est à écrire, et la composition suffit à annoncer.
		$this->removeLine($eContractProduct);

		$eDistributionRead = $this->held($eProducer, $eDistributionSecond);

		$this->assertFalse($eDistributionRead['contentWritable'], 'une date sans formule simple a encore un contenu à écrire');
		$this->assertEquals(DistributionContent::ANNOUNCED, $eDistributionRead['contentState'], 'une date dont la seule formule est composée n\'est pas annoncée par sa composition');

	}

	public function testThePanelReadsTheCompositionOfItsDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eContractProduct = $this->contractProduct($eContract, $eProduct);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);

		[$eDistributionFirst, $eDistributionSecond] = [$this->nth($cDistribution, 0), $this->nth($cDistribution, 1)];

		// Le texte de la formule composée, écrit avant qu'elle le soit, ne fait pas repartir d'une date.
		$this->writeDirectly($eDistributionFirst, $eContractProductComposite, 'Carottes et poireaux');

		$eDistributionPanel = $this->panel($eProducer, $eDistributionSecond);

		$this->assertTrue($eDistributionPanel['eDistributionPrevious']->empty(), 'le texte d\'une formule composée fait repartir d\'une date');

		$eContractProductPanel = $eDistributionPanel['cContractProductContent'][$eContractProductComposite['id']];

		$this->assertEquals([$this->ingredientName($eProductComposite)], $eContractProductPanel['product']['cItemIngredient']->makeArray(fn(\selling\Item $eItem) => $eItem['name']), 'le panneau ne lit pas la composition de la date de livraison');
		$this->assertEquals(\product\Product::PRIVATE, $eContractProductPanel['product']['compositionVisibility'], 'le panneau ne lit pas la visibilité de la composition');
		$this->assertTrue($eDistributionPanel['cContractProductContent'][$eContractProduct['id']]->offsetExists('eDistributionContentDraft'), 'la formule simple n\'a pas de brouillon');
		$this->assertFalse($eContractProductPanel->offsetExists('eDistributionContentDraft'), 'la formule composée a un brouillon');

		$this->executePage('amap/index:doContent', $this->input($eProducer, $eDistributionFirst, [
			$eContractProduct['id'] => '1 kg de pommes'
		]));

		$eDistributionPanel = $this->panel($eProducer, $eDistributionSecond);

		$this->assertEquals($eDistributionFirst['id'], $eDistributionPanel['eDistributionPrevious']['id'], 'le contenu de la formule simple ne fait pas repartir de la date d\'avant');
		$this->assertTrue($this->panel($eProducer, $eDistributionFirst)['cContractProductContent'][$eContractProductComposite['id']]['product']['cItemIngredient']->empty(), 'une date sans composition lit celle d\'une autre date');

	}

	public function testAContentPostedForAComposedFormulaRefusesTheGesture(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eContractProduct = $this->contractProduct($eContract, $eProduct);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);

		$eDistribution = $this->nth($cDistribution, 0);

		[, $fails] = $this->executePage('amap/index:doContent', $this->input($eProducer, $eDistribution, [
			$eContractProduct['id'] => '1 kg de pommes',
			$eContractProductComposite['id'] => 'Carottes et poireaux'
		]));

		$this->assertEquals('DistributionContent::composition', $fails, 'un contenu posté pour une formule composée ne refuse pas le geste par son nom');
		$this->assertEquals([], $this->contents($eDistribution), 'le geste refusé a écrit');

	}

	public function testTheMemberReadsThePublicCompositionInsteadOfTheText(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , $eProductComposite, $ePoint, $cDistribution] = $this->composedScene();

		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);

		[$eDistributionFirst, $eDistributionSecond] = [$this->nth($cDistribution, 0), $this->nth($cDistribution, 1)];

		$eCustomer = $this->customer($eStructureAmap, 'Noé');
		$this->engage($eStructureAmap, $eContract, $eCustomer, $eProductComposite, $ePoint, $cDistribution);

		$this->writeDirectly($eDistributionFirst, $eContractProductComposite, 'Carottes et poireaux');
		$this->writeDirectly($eDistributionSecond, $eContractProductComposite, 'Poireaux seuls');

		$this->assertEquals(['Carottes et poireaux', []], $this->home($eStructureAmap, $eCustomer), 'sans composition, l\'adhérent ne lit pas le texte écrit pour la date');

		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($eDistributionFirst))->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$this->assertEquals([NULL, []], $this->home($eStructureAmap, $eCustomer), 'une composition cachée laisse lire le texte ou ses lignes');

		$this->publish($eProductComposite);

		$this->assertEquals([NULL, [$this->ingredientName($eProductComposite)]], $this->home($eStructureAmap, $eCustomer), 'l\'adhérent ne lit pas la composition publique à la place du texte');

	}

	public function testTheSheetReadsTheCompositionEvenHidden(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eContractProduct = $this->contractProduct($eContract, $eProduct);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);

		[$eDistributionFirst, $eDistributionSecond] = [$this->nth($cDistribution, 0), $this->nth($cDistribution, 1)];

		$cContractProductSheet = $this->sheetContent($eProducer, $eDistributionSecond);

		$this->assertEquals([$eContractProductComposite['id']], $cContractProductSheet->getKeys(), 'la feuille porte la formule simple sans contenu, ou pas la formule composée');
		$this->assertEquals([$this->ingredientName($eProductComposite)], $cContractProductSheet[$eContractProductComposite['id']]['product']['cItemIngredient']->makeArray(fn(\selling\Item $eItem) => $eItem['name']), 'la feuille ne lit pas la composition cachée');

		$this->executePage('amap/index:doContent', $this->input($eProducer, $eDistributionFirst, [
			$eContractProduct['id'] => '1 kg de pommes'
		]));

		$cContractProductSheet = $this->sheetContent($eProducer, $eDistributionFirst);

		$this->assertEquals([$eContractProduct['id'], $eContractProductComposite['id']], $cContractProductSheet->getKeys(), 'la feuille ne range pas la formule écrite et la formule composée comme le contrat');
		$this->assertTrue($cContractProductSheet[$eContractProductComposite['id']]['product']['cItemIngredient']->empty(), 'la feuille lit une composition sur une date qui n\'en a pas');
		$this->assertTrue($cContractProductSheet[$eContractProductComposite['id']]['eDistributionContent']->empty(), 'la formule composée porte un contenu qui n\'a pas été écrit');

	}

	public function testTheQuantitiesGestureWritesItsDateOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);

		[$eDistributionFirst, $eDistributionSecond, $eDistributionThird] = [$this->nth($cDistribution, 0), $this->nth($cDistribution, 1), $this->nth($cDistribution, 2)];

		$this->assertEquals([TRUE, TRUE, TRUE], $this->quantities($eProducer, [$eDistributionFirst, $eDistributionSecond, $eDistributionThird]), 'une date neuve ne montre pas les quantités');

		$this->assertEquals([\ViewAction::class, NULL], $this->hideQuantities($eProducer, $eDistributionSecond), 'le geste des quantités est refusé');
		$this->assertEquals([TRUE, FALSE, TRUE], $this->quantities($eProducer, [$eDistributionFirst, $eDistributionSecond, $eDistributionThird]), 'le geste n\'a pas écrit la date visée seule');

		// Une livraison annulée n'est plus une date que le producteur tient.
		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($eDistributionThird)
			->update(['status' => DistributionHolder::CANCELED]);

		$this->assertEquals(\NotExistsAction::class, $this->hideQuantities($eProducer, $eDistributionThird)[0], 'le geste sur une date que le producteur ne tient pas ne rend pas 404');
		$this->assertEquals([TRUE], $this->quantities($eProducer, [$eDistributionThird]), 'le geste refusé a écrit');

	}

	public function testTheMemberReadsTheIngredientsWithoutQuantities(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , $eProductComposite, $ePoint, $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);

		[$eDistributionFirst, $eDistributionSecond, $eDistributionThird] = [$this->nth($cDistribution, 0), $this->nth($cDistribution, 1), $this->nth($cDistribution, 2)];

		$eCustomer = $this->customer($eStructureAmap, 'Noé');
		$this->engage($eStructureAmap, $eContract, $eCustomer, $eProductComposite, $ePoint, $cDistribution);

		$this->publish($eProductComposite);

		// La carte lit la deuxième date, la première de la composition.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($eDistributionFirst))->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$this->hideByOtherProducer($eStructureAmap, $eProducer, $eDistributionSecond);
		$this->hideQuantities($eProducer, $eDistributionThird);

		$this->assertTrue($this->homeLine($eStructureAmap, $eCustomer)['contentQuantities'], 'le choix d\'un autre producteur ou d\'une autre date cache les quantités');

		$this->hideQuantities($eProducer, $eDistributionSecond);

		$eSubscriptionDistribution = $this->homeLine($eStructureAmap, $eCustomer);

		$this->assertFalse($eSubscriptionDistribution['contentQuantities'], 'la carte montre les quantités que le producteur cache à cette date');
		$this->assertEquals($this->ingredientName($eProductComposite), DistributionContentUi::getMemberContent($eSubscriptionDistribution), 'l\'adhérent ne lit pas les ingrédients seuls');

		$eContractProductPanel = $this->panel($eProducer, $eDistributionSecond)['cContractProductContent'][$eContractProductComposite['id']];

		$this->assertEquals([$this->ingredientName($eProductComposite)], $eContractProductPanel['product']['cItemIngredient']->makeArray(fn(\selling\Item $eItem) => $eItem['name']), 'le panneau ne lit plus la composition cachée sans quantités');
		$this->assertEquals([$this->ingredientName($eProductComposite)], $this->sheetContent($eProducer, $eDistributionSecond)[$eContractProductComposite['id']]['product']['cItemIngredient']->makeArray(fn(\selling\Item $eItem) => $eItem['name']), 'la feuille ne lit plus la composition');

	}

	public function testTheOrderOfAHiddenDateShowsNoQuantities(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , $eProductComposite, $ePoint, $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);

		[$eDistributionFirst, $eDistributionSecond] = [$this->nth($cDistribution, 0), $this->nth($cDistribution, 1)];

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProductComposite, $ePoint, $cDistribution);
		$this->publish($eProductComposite);
		$this->serve($eContract, $cDistribution, 2);

		$eSale = $this->saleRead($this->salesOn($eDistributionSecond)->first());

		if($this->assertDecorPresent($this->orderQuantities($eSale) === [TRUE], 'la vente de la deuxième date porte une ligne composée qui garde ses ingrédients') === FALSE) {
			return;
		}

		$this->hideByOtherProducer($eStructureAmap, $eProducer, $eDistributionSecond);
		$this->hideQuantities($eProducer, $eDistributionFirst);

		$this->assertEquals([TRUE], $this->orderQuantities($eSale), 'le choix d\'un autre producteur ou d\'une autre date cache les quantités de la commande');

		$this->hideQuantities($eProducer, $eDistributionSecond);

		$this->assertEquals([FALSE], $this->orderQuantities($eSale), 'la commande montre les quantités que le producteur cache à sa date');

	}

	/**
	 * Une composition ne couvre une date que si elle a commencé, n'est pas close, et porte au moins
	 * une ligne : une composition vidée ne donne aucun contenu à lire, et la fiche dirait annoncée une
	 * date que le panneau dit sans composition.
	 */
	public function testACompositionClosedOrEmptyDoesNotCoverTheDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);

		[$dateFirst, $dateSecond, $dateThird] = [
			$this->getDeliveryDate($this->nth($cDistribution, 0)),
			$this->getDeliveryDate($this->nth($cDistribution, 1)),
			$this->getDeliveryDate($this->nth($cDistribution, 2))
		];

		$cProduct = new \Collection([$eProductComposite]);
		$dates = [$dateFirst, $dateSecond, $dateThird];

		$this->assertEquals([$eProductComposite['id'] => [$dateFirst => FALSE, $dateSecond => TRUE, $dateThird => TRUE]], \selling\SaleLib::getHasIngredientsByDates($cProduct, $dates), 'la composition ne couvre pas les dates à partir de la sienne');

		$eSale = \selling\Sale::model()
			->select('id')
			->whereCompositionOf($eProductComposite)
			->get();

		// Close le jour de la deuxième date, comme `SaleLib::reorderComposition()` la refermerait la
		// veille d'une composition suivante : en poster une seconde par l'API n'éprouverait rien de plus
		// que la borne, et la transaction de la méthode défait l'écriture.
		\selling\Sale::model()->update($eSale, ['compositionEndAt' => $dateSecond]);

		$this->assertEquals([$eProductComposite['id'] => [$dateFirst => FALSE, $dateSecond => TRUE, $dateThird => FALSE]], \selling\SaleLib::getHasIngredientsByDates($cProduct, $dates), 'une composition close couvre encore la date d\'après, ou plus son dernier jour');

		// Une composition sans ligne, état que des compositions de la dev portent : ses lignes sont
		// retirées en direct, la transaction de la méthode les remettant.
		\selling\Item::model()
			->whereSale($eSale)
			->delete();

		$this->assertEquals([$eProductComposite['id'] => [$dateFirst => FALSE, $dateSecond => FALSE, $dateThird => FALSE]], \selling\SaleLib::getHasIngredientsByDates($cProduct, $dates), 'une composition sans ligne couvre la date');
		$this->assertEquals([$eProductComposite['id']], $this->held($eProducer, $this->nth($cDistribution, 1))['cProductWithoutComposition']->getKeys(), 'la fiche ne dit pas sans composition une date dont la composition est vide');

	}

	public function testTheMissingCompositionOpensOnTheDateOfTheDistribution(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);

		// Le pli ne propose la composition en tête que si rien d'autre ne manque à la date.
		$this->removeLine($this->contractProduct($eContract, $eProduct));

		[$eDistributionFirst, $eDistributionSecond] = [$this->nth($cDistribution, 0), $this->nth($cDistribution, 1)];

		$expected = [
			'structure' => (string)$eProducer['producer']['id'],
			'compositionOf' => (string)$eProductComposite['id'],
			'deliveredAt' => $eDistributionFirst['shopDate']['deliveryDate'],
			'origin' => (string)$eDistributionFirst['id']
		];

		$deck = $this->compositionLinks($this->deckHtml($eProducer, $eDistributionFirst));
		$panel = $this->compositionLinks($this->panelHtml($eProducer, $eDistributionFirst));

		$this->assertEquals([$expected], $deck, 'le pli n\'ouvre pas la composition à la date de la distribution');
		$this->assertEquals([$expected], $panel, 'le panneau n\'ouvre pas la composition à la date de la distribution');

		// Le formulaire que le lien ouvre : la date passée tient, pour ce produit. Il attend d'une structure
		// le pays vérifié, que le décor laisse comme la création le pose et que la transaction remet.
		\structure\Structure::model()->update($eProducer['producer'], ['verifiedCountry' => TRUE]);

		$action = $this->executePageAction('selling/sale:create', $expected, 'GET');
		$this->assertTrue($action instanceof \ViewAction, 'le lien n\'ouvre pas le formulaire de composition');

		$eSale = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->e;

		$this->assertEquals($eDistributionFirst['shopDate']['deliveryDate'], $eSale['deliveredAt'], 'le formulaire ne part pas de la date de la distribution');
		$this->assertEquals($eProductComposite['id'], $eSale['compositionOf']['id'], 'le formulaire ne compose pas le produit de la formule');

		$this->assertEquals([], $this->compositionLinks($this->deckHtml($eProducer, $eDistributionSecond)), 'le pli d\'une date déjà couverte propose une composition');
		$this->assertEquals([], $this->compositionLinks($this->panelHtml($eProducer, $eDistributionSecond)), 'le panneau d\'une date déjà couverte propose une composition');

	}

	/** Le bug : la composition enregistrée menait à l'écran du produit, et la distribution était à retrouver. */
	public function testTheCompositionBringsBackToTheDistribution(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// Rattaché le premier, l'autre producteur de l'AMAP se lit avant celui qui compose
		$eProducerOther = $this->link($this->structureSecond);

		[, $eContract, , $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eDistribution = $this->nth($cDistribution, 0);

		DistributionHolderLib::create(new DistributionHolder([
			'distribution' => $eDistribution,
			'producer' => $eProducerOther
		]));

		\structure\Structure::model()->update($eProducer['producer'], ['verifiedCountry' => TRUE]);

		$url = $this->createComposition($eProductComposite, $eDistribution['shopDate']['deliveryDate'], $eDistribution['id']);

		$this->assertEquals(
			'/ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/contrats/'.$eContract['id'].'/distributions?date='.$eDistribution['id'].'&success=selling\\Sale::createdComposition#amap-contract-coming',
			$url,
			'la composition enregistrée ne ramène pas à la distribution'
		);

		$this->assertEquals([], $this->held($eProducer, $eDistribution)['cProductWithoutComposition']->getKeys(), 'décor : la composition n\'est pas posée à la date');

	}

	/** Le bug : un panier vendu dans deux contrats ramenait au premier par ordre alphabétique, quel que soit le contrat quitté. */
	public function testTheCompositionBringsBackToTheContractItLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$this->removeLine($this->contractProduct($eContract, $eProduct));

		$eDistribution = $this->nth($cDistribution, 0);
		$deliveryDate = $eDistribution['shopDate']['deliveryDate'];

		$eContractSecond = $this->contractWith($eContract, $eProductComposite, $cDistribution);

		\structure\Structure::model()->update($eProducer['producer'], ['verifiedCountry' => TRUE]);

		$contracts = fn(string $html): array => array_values(array_unique(array_column($this->compositionLinks($html), 'originContract')));

		// Les liens avant toute composition, qui couvrirait la date et les retirerait
		foreach([$eContract, $eContractSecond] as $eContractFrom) {
			$this->assertEquals([(string)$eContractFrom['id']], $contracts($this->deckHtml($eProducer, $eDistribution, $eContractFrom)), 'le pli ne dit pas de quel contrat il part');
			$this->assertEquals([(string)$eContractFrom['id']], $contracts($this->panelHtml($eProducer, $eDistribution, $eContractFrom)), 'le panneau ne dit pas de quel contrat il part');
		}

		foreach([$eContract, $eContractSecond] as $days => $eContractFrom) {

			$html = $this->compositionForm([
				'structure' => $eProducer['producer']['id'],
				'compositionOf' => $eProductComposite['id'],
				'deliveredAt' => $deliveryDate,
				'origin' => (string)$eDistribution['id'],
				'originContract' => (string)$eContractFrom['id']
			]);

			$this->assertEquals([(string)$eContractFrom['id']], $contracts($html), 'les liens de « Repartir de » perdent le contrat');
			$this->assertEquals(1, preg_match('/<input(?=[^>]*name="originContract")(?=[^>]*value="'.$eContractFrom['id'].'")/', $html), 'le formulaire perd le contrat');

			// Un jour avant la distribution, puis deux : une composition ne se pose qu'une fois à une date
			$url = $this->createComposition($eProductComposite, date('Y-m-d', strtotime($deliveryDate.' - '.($days + 1).' days')), $eDistribution['id'], $eContractFrom['id']);

			$this->assertTrue(str_contains($url, '/contrats/'.$eContractFrom['id'].'/distributions?date='.$eDistribution['id']), 'la composition ne ramène pas au contrat quitté : '.$url);

		}

		$url = $this->createComposition($eProductComposite, date('Y-m-d', strtotime($deliveryDate.' - 3 days')), $eDistribution['id'], 1);

		$this->assertTrue(str_contains($url, '/distributions?date='.$eDistribution['id']), 'un contrat qui ne vend pas ce produit perd la distribution : '.$url);
		$this->assertFalse(str_contains($url, '/contrats/1/'), 'l\'adresse suit un contrat reçu sans le vérifier : '.$url);

	}

	/** Archivé avant sa fin, le contrat sert encore ses paniers : la composition se demande et ramène à sa date. */
	public function testAnArchivedContractStillWaitsForItsComposition(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , $eProductComposite, $ePoint, $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eDistribution = $this->nth($cDistribution, 0);
		$eDistributionFree = $this->nth($cDistribution, 1);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProductComposite, $ePoint, $cDistribution, [$eDistribution['id']]);

		$this->executePageAction('amap/contract:doArchive', ['id' => $eContract['id']]);
		$this->assertEquals(Contract::ARCHIVED, Contract::model()->whereId($eContract)->getValue('status'), 'décor : le contrat n\'est pas archivé');

		$this->assertEquals(
			[[$eProductComposite['id']], []],
			[$this->held($eProducer, $eDistribution)['cProductWithoutComposition']->getKeys(), $this->held($eProducer, $eDistributionFree)['cProductWithoutComposition']->getKeys()],
			'la composition d\'un panier dû n\'est plus demandée, ou celle d\'une date sans panier l\'est encore'
		);

		$eProductComposite['structure'] = $eProducer['producer'];

		$this->assertEquals(
			[$eContract['id'], NULL],
			[
				DistributionContentLib::getOrigin($eProductComposite, $eDistribution['id'], $eContract['id'])['eContract']['id'] ?? NULL,
				DistributionContentLib::getOrigin($eProductComposite, $eDistributionFree['id'], $eContract['id'])['eContract']['id'] ?? NULL
			],
			'la composition d\'un panier dû ne ramène pas à sa date, ou une date sans panier sert d\'origine'
		);

	}

	public function testTheUnitOfTheStructureIsReadAsWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 3);

		$this->connect($this->userProducer);

		$this->executePage('product/unit:doCreate', ['structure' => $this->structureFirst, 'singular' => 'p\'tit pot', 'plural' => 'p\'tits pots', 'short' => 'p\'tit', 'type' => \product\Unit::INTEGER, 'approximate' => '0']);
		$eUnit = \product\Unit::model()->select('id')->whereStructure($this->structureFirst)->whereShort('p\'tit')->get();

		$this->assertTrue($eUnit->notEmpty(), 'témoin : l\'unité n\'est pas créée');

		// Écrit en direct : `product()` pose des produits sans unité, et ce test n'éprouve rien de leur fiche.
		$eProductIngredient = $this->product(2.0);
		\product\Product::model()->whereId('IN', [$eProduct['id'], $eProductIngredient['id']])->update(['unit' => $eUnit]);
		$eProductIngredient['unit'] = $eUnit;

		$eDistribution = $this->nth($cDistribution, 1);
		$eProductComposite = $this->composite($eContract, \Clock::date(), $eProductIngredient);

		$path = 'ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'];

		// Un brouillon porte le champ de la quantité et l'exemple du panier
		$this->tune($eContract, ['status' => Contract::DRAFT]);

		$this->connect($this->userProducer);
		$html = $this->renderRoute($path.'/contrats/'.$eContract['id'].'/produits');

		$this->assertTrue(str_contains($html, s("Exemple de panier")) and str_contains($html, 'name="number['), 'témoin : les produits du brouillon ne portent ni exemple, ni quantité');
		$this->assertUnit($html, 'les produits du contrat');

		// Le panneau d'ajout pose cette unité par `textContent`
		$action = $this->executePageAction('amap/contract:queryProduct', ['id' => $eContract['id'], 'query' => '']);
		$results = ContractProductUi::getAutocompleteResults(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->cProduct);

		$this->assertEquals(["p'tit\u{a0}pot"], array_values(array_unique(array_filter(array_column($results, 'unit')))), 'l\'unité du produit choisi ne se lit pas comme elle est écrite');

		$this->tune($eContract, ['status' => Contract::OPEN]);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProductComposite, $ePoint, $cDistribution);

		$this->connect($this->userProducer);
		$this->assertUnit($this->renderRoute($path.'/distributions/'.$eDistribution['id'].'/feuille'), 'la feuille');

	}

	/** L'origine arrive par un formulaire : celle d'un autre producteur, ou d'un autre produit, n'ouvre rien. */
	public function testAnOriginThatIsNotADeliveryOfTheProductKeepsTheScreenOfTheProduct(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);

		[$eDistributionFirst, $eDistributionSecond] = [$this->nth($cDistribution, 0), $this->nth($cDistribution, 1)];

		// Un second produit composé, retiré du contrat : sa composition s'ajoute encore, hors de l'AMAP
		$this->connect(self::USER);
		$eProductOut = $this->composite($eContract, $eDistributionSecond['shopDate']['deliveryDate']);
		$this->connect($this->userProducer);
		$this->removeLine($this->contractProduct($eContract, $eProductOut));

		// La deuxième date passe à un autre producteur de l'AMAP
		$eProducerOther = $this->link($this->structureSecond);

		DistributionHolder::model()
			->whereDistribution($eDistributionSecond)
			->whereProducer($eProducer)
			->update(['producer' => $eProducerOther]);

		\structure\Structure::model()->update($eProducer['producer'], ['verifiedCountry' => TRUE]);

		$deliveryDate = $eDistributionFirst['shopDate']['deliveryDate'];
		$day = fn(int $days): string => date('Y-m-d', strtotime($deliveryDate.' - '.$days.' days'));

		$cases = [
			'sans origine' => [$eProductComposite, $day(1), NULL],
			'origine inconnue' => [$eProductComposite, $day(2), 'zz'],
			'date d\'un autre producteur' => [$eProductComposite, $day(3), $eDistributionSecond['id']],
			'contrat sans ce produit' => [$eProductOut, $day(4), $eDistributionFirst['id']]
		];

		foreach($cases as $case => [$eProduct, $deliveredAt, $origin]) {

			$this->assertEquals(
				\product\ProductUi::url($eProduct).'?success=selling\\Sale::createdComposition',
				$this->createComposition($eProduct, $deliveredAt, $origin),
				$case.' : la composition ne mène pas à l\'écran du produit'
			);

		}

	}

	/** Le bug : un départ choisi dans « Repartir de » rouvrait le formulaire sans la distribution d'où il venait. */
	public function testTheOriginFollowsTheFormAndItsRestarts(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eDistribution = $this->nth($cDistribution, 0);

		\structure\Structure::model()->update($eProducer['producer'], ['verifiedCountry' => TRUE]);

		$input = [
			'structure' => $eProducer['producer']['id'],
			'compositionOf' => $eProductComposite['id'],
			'deliveredAt' => $eDistribution['shopDate']['deliveryDate']
		];

		foreach([
			'depuis la distribution' => (string)$eDistribution['id'],
			'depuis le produit' => NULL
		] as $case => $origin) {

			$html = $this->compositionForm($input + (($origin === NULL) ? [] : ['origin' => $origin]));

			$links = array_filter($this->compositionLinks($html), fn(array $parameters) => ($parameters['from'] ?? NULL) === 'sale');

			$this->assertDiffer([], $links, $case.' : décor : aucun départ n\'est proposé');
			$this->assertEquals([$origin], array_values(array_unique(array_map(fn(array $parameters) => $parameters['origin'] ?? NULL, $links))), $case.' : les liens de « Repartir de » ne portent pas la bonne origine');

			$this->assertEquals($origin !== NULL, preg_match('/<input[^>]*name="origin"[^>]*value="'.$eDistribution['id'].'"|<input[^>]*value="'.$eDistribution['id'].'"[^>]*name="origin"/', $html) === 1, $case.' : le formulaire ne porte pas la bonne origine');
			$this->assertEquals($origin !== NULL, str_contains($html, 'name="origin"'), $case.' : le champ de l\'origine');

		}

	}

	/** Le bug : deux paniers vendus chacun dans deux contrats se lisaient « 4 produits », et le geste direct se retirait. */
	public function testTheSameProductInTwoContractsWaitsForOneComposition(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$this->removeLine($this->contractProduct($eContract, $eProduct));

		$this->contractWith($eContract, $eProductComposite, $cDistribution);

		$eDistributionFirst = $this->nth($cDistribution, 0);
		$eDistributionRead = $this->held($eProducer, $eDistributionFirst);

		$this->assertEquals(2, $eDistributionRead['cContractProductContent']->count(), 'témoin : la date ne porte pas les formules des deux contrats');
		$this->assertEquals([$eProductComposite['id']], $eDistributionRead['cProductWithoutComposition']->getKeys(), 'le produit vendu dans deux contrats compte deux fois');
		$this->assertEquals([(string)$eProductComposite['id']], array_column($this->compositionLinks($this->deckHtml($eProducer, $eDistributionFirst)), 'compositionOf'), 'le pli ne propose pas la seule composition qui manque');

	}

	public function testWithoutAnyProductTheContentIsWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $eProductComposite, $ePoint, $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);
		$this->removeLine($this->contractProduct($eContract, $eProduct));

		$this->connect(self::USER);
		$eCustomer = $this->customer($eStructureAmap, 'Noé', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);
		$this->engage($eStructureAmap, $eContract, $eCustomer, $eProductComposite, $ePoint, $cDistribution);

		$this->connect($this->userProducer);
		$this->withdrawProducts();

		$eDistributionFirst = $this->nth($cDistribution, 0);

		$deck = $this->deckHtml($eProducer, $eDistributionFirst);

		$this->assertTrue(str_contains($deck, 'Écrire le contenu') and str_contains($deck, 'À annoncer'), 'le pli ne propose pas d\'écrire le contenu : '.$this->flatten($deck));
		$this->assertFalse(str_contains($deck, 'composition'), 'le pli demande une composition que rien ne peut remplir : '.$this->flatten($deck));

		$panel = $this->panelHtml($eProducer, $eDistributionFirst);

		$this->assertTrue(str_contains($panel, 'name="content['.$eContractProductComposite['id'].']"'), 'le panneau n\'offre pas de champ au panier composé : '.$this->flatten($panel));
		$this->assertEquals([], $this->compositionLinks($panel), 'le panneau propose une composition que rien ne peut remplir');

		$this->executePage('amap/index:doContent', $this->input($eProducer, $eDistributionFirst, [$eContractProductComposite['id'] => 'Salade, radis']));
		$this->assertEquals([$eContractProductComposite['id'] => 'Salade, radis'], $this->contents($eDistributionFirst), 'le contenu n\'est pas enregistré');

		$this->assertEquals(DistributionContent::ANNOUNCED, $this->held($eProducer, $eDistributionFirst)['contentState'], 'la date reste à annoncer une fois le contenu écrit');
		$this->assertEquals('Salade, radis', $this->sheetContent($eProducer, $eDistributionFirst)->first()['eDistributionContent']['content'], 'la feuille ne porte pas le contenu');

		$this->connect($this->userEmployee);
		$this->assertEquals(['Salade, radis', []], $this->home($eStructureAmap, $eCustomer), 'l\'adhérent ne lit pas le contenu');

	}

	public function testAProductOrACompositionTakesTheContentBack(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);
		$this->removeLine($this->contractProduct($eContract, $eProduct));

		$eDistributionFirst = $this->nth($cDistribution, 0);
		$field = 'name="content['.$eContractProductComposite['id'].']"';

		$this->withdrawProducts();

		$this->assertFalse(str_contains($this->panelHtml($eProducer, $this->nth($cDistribution, 1)), $field), 'le contenu s\'écrit sur une date que la composition couvre');

		// Le panier se vend aux particuliers : un produit réservé aux professionnels n'y entre pas
		\product\Product::model()
			->whereId($eProduct)
			->update(['status' => \product\Product::ACTIVE, 'private' => FALSE, 'pro' => TRUE]);

		$this->assertTrue(str_contains($this->panelHtml($eProducer, $eDistributionFirst), $field), 'un produit réservé aux professionnels retire le champ d\'un panier vendu aux particuliers');

		$this->executePage('amap/index:doContent', $this->input($eProducer, $eDistributionFirst, [$eContractProductComposite['id'] => 'Salade, radis']));

		\product\Product::model()
			->whereId($eProduct)
			->update(['private' => TRUE]);

		$panel = $this->panelHtml($eProducer, $eDistributionFirst);

		$this->assertFalse(str_contains($panel, $field), 'le contenu s\'écrit encore quand un produit peut entrer dans le panier');
		$this->assertTrue(str_contains($panel, 'Salade, radis'), 'le panneau ne dit plus ce que l\'adhérent lit : '.$this->flatten($panel));
		$this->assertEquals(1, count($this->compositionLinks($panel)), 'le panneau ne propose pas la composition');

		$this->assertEquals([\FailAction::class, 'DistributionContent::composition'], $this->executePage('amap/index:doContent', $this->input($eProducer, $eDistributionFirst, [$eContractProductComposite['id'] => 'Navets'])), 'le contenu posté est accepté');
		$this->assertEquals([$eContractProductComposite['id'] => 'Salade, radis'], $this->contents($eDistributionFirst), 'le contenu refusé est écrit');

	}

	public function testAContentWithoutProductStartsFromThePreviousDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[, $eContract, , , $cDistribution] = $this->scene(weeks: 4);

		$eProductComposite = $this->composite($eContract, $this->getDeliveryDate($this->nth($cDistribution, 3)));

		$this->connect($this->userProducer);
		$this->withdrawProducts();

		$eProducer = $this->producer($eContract);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);

		$this->executePage('amap/index:doContent', $this->input($eProducer, $this->nth($cDistribution, 0), [$eContractProductComposite['id'] => 'Salade, radis']));

		$eDistributionPanel = $this->panel($eProducer, $this->nth($cDistribution, 1));

		$this->assertTrue($eDistributionPanel['eDistributionPrevious']->is($this->nth($cDistribution, 0)), 'le panneau ne reprend pas la date d\'avant');
		$this->assertEquals('Salade, radis', $eDistributionPanel['cContractProductContent'][$eContractProductComposite['id']]['eDistributionContentDraft']['content'], 'le champ ne reprend pas le contenu de la date d\'avant');

	}

	public function testTheSameContentOfTwoContractsIsReadOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eContractProductComposite = $this->contractProduct($eContract, $eProductComposite);
		$this->removeLine($this->contractProduct($eContract, $eProduct));

		$this->connect(self::USER);

		$eContractSecond = $this->contract(
			$eContract['producer'],
			$this->getDeliveryDate($this->nth($cDistribution, 0)),
			$this->getDeliveryDate($this->nth($cDistribution, 2))
		);

		$this->line($eContractSecond, $eProductComposite, ContractProductLib::getByContract($eContract)->first()['catalog']);
		$this->open($eContractSecond);

		$this->connect($this->userProducer);

		$eContractProductSecond = $this->contractProduct($eContractSecond, $eProductComposite);
		$nameSecond = encode(ContractLib::getByProducerAndId($eProducer, $eContractSecond['id'])['name']);

		foreach([0 => 'sans composition', 1 => 'couverte par sa composition'] as $rank => $case) {

			$panel = $this->panelHtml($eProducer, $this->nth($cDistribution, $rank));

			$this->assertEquals(1, substr_count($panel, encode($eProductComposite['name'])), 'le panneau d\'une date '.$case.' liste le panier une fois par contrat : '.$this->flatten($panel));
			$this->assertFalse(str_contains($panel, $nameSecond), 'le panneau d\'une date '.$case.' nomme un contrat : '.$this->flatten($panel));

			$cContractProductSheet = $this->sheetContent($eProducer, $this->nth($cDistribution, $rank));

			$this->assertEquals([1, FALSE], [$cContractProductSheet->count(), $cContractProductSheet->first()['sharedProduct']], 'la feuille d\'une date '.$case.' lit le panier une fois par contrat');

		}

		$eDistributionFirst = $this->nth($cDistribution, 0);

		$this->writeDirectly($eDistributionFirst, $eContractProductComposite, 'Salade, radis');
		$this->writeDirectly($eDistributionFirst, $eContractProductSecond, 'Salade, navets');

		$panel = $this->panelHtml($eProducer, $eDistributionFirst);

		$this->assertTrue(str_contains($panel, 'Salade, radis') and str_contains($panel, 'Salade, navets') and str_contains($panel, $nameSecond), 'le panneau tait l\'un des deux textes, ou son contrat : '.$this->flatten($panel));
		$this->assertEquals([TRUE, TRUE], array_values($this->sheetContent($eProducer, $eDistributionFirst)->makeArray(fn(ContractProduct $e) => $e['sharedProduct'])), 'la feuille ne nomme pas les deux contrats dont les textes diffèrent');

	}

	public function testWithoutAnswerOnVatTheLinksKeepTheProduct(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eProduct, $eProductComposite, , $cDistribution] = $this->composedScene();

		$eProducer = $this->producer($eContract);
		$eDistributionFirst = $this->nth($cDistribution, 0);

		$this->removeLine($this->contractProduct($eContract, $eProduct));

		$this->assertEquals(1, count($this->compositionLinks($this->deckHtml($eProducer, $eDistributionFirst))), 'témoin : la structure qui a répondu n\'a pas le lien');

		// L'état d'une structure qui n'a jamais répondu, que `build()` ne saurait rendre : la question n'a pas de
		// réponse vide. Le mémo de la configuration ne voit pas une écriture directe.
		\structure\Configuration::model()
			->whereStructure($eProducer['producer'])
			->update(['hasVat' => NULL]);

		\structure\ConfigurationLib::forget($eProducer['producer']);

		$this->assertFalse(new \selling\Sale(['structure' => $this->producer($eContract)['producer']])->acceptCreate(), 'prémisse : la structure crée encore une vente');

		foreach([
			'le pli' => $this->deckHtml($eProducer, $eDistributionFirst),
			'le panneau' => $this->panelHtml($eProducer, $eDistributionFirst)
		] as $screen => $html) {

			$this->assertEquals([], $this->compositionLinks($html), $screen.' mène à un formulaire qui refuse la structure');
			$this->assertTrue(str_contains($html, 'href="'.\product\ProductUi::url($eProductComposite).'"'), $screen.' ne mène plus à l\'écran du produit, qui pose la question');

		}

	}

	/**
	 * Le contrat de `scene()`, sa formule simple, et une formule composée dont la composition vaut à
	 * partir de la deuxième date. Les pages s'éprouvent au nom du producteur, comme
	 * `ContractComposed.t.php`.
	 */
	private function composedScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 3);

		$eProductComposite = $this->composite($eContract, $this->getDeliveryDate($this->nth($cDistribution, 1)));

		$this->connect($this->userProducer);

		return [$eStructureAmap, $eContract, $eProduct, $eProductComposite, $ePoint, $cDistribution];

	}

	/** L'unité « p'tit » se lit sur cet écran, et nulle part encodée deux fois. */
	private function assertUnit(string $html, string $screen): void {
		$this->assertEquals([TRUE, 0], [str_contains($html, encode('p\'tit')), substr_count($html, encode(encode('p\'tit')))], $screen.' : l\'unité ne se lit pas comme elle est écrite');
	}

	private function contractProduct(Contract $eContract, \product\Product $eProduct): ContractProduct {

		return ContractProduct::model()
			->select(['id'])
			->whereContract($eContract)
			->whereProduct($eProduct)
			->get();

	}

	/** Le nom de l'unique ingrédient de la composition, celui que `postComposition()` a posé. */
	private function ingredientName(\product\Product $eProductComposite): string {

		return \selling\Item::model()
			->select(['name'])
			->join(\selling\Sale::model(), 'm1.sale = m2.id')
			->where('m2.compositionOf', $eProductComposite)
			->get()['name'];

	}

	/**
	 * Un texte écrit pour une formule composée : le panneau le refuse, et ce texte n'existe que pour
	 * une formule écrite avant de devenir composée. Le Lib l'écrit sans `build()`, qui ne jugerait
	 * qu'une longueur que le décor choisit.
	 */
	private function writeDirectly(Distribution $eDistribution, ContractProduct $eContractProduct, string $content): void {

		DistributionContentLib::create(new DistributionContent([
			'distribution' => $eDistribution,
			'contractProduct' => $eContractProduct,
			'content' => $content
		]));

	}

	/**
	 * La composition rendue publique, écrite en direct : `CompositeFixtureTest` la monte cachée, et
	 * `build()` ne jugerait que l'appartenance de la valeur à son enum.
	 */
	private function publish(\product\Product $eProduct): void {

		$eProduct['compositionVisibility'] = \product\Product::PUBLIC;

		\product\Product::model()->select(['compositionVisibility'])->update($eProduct);

	}

	/**
	 * Le producteur n'a plus aucun produit à mettre dans un panier, ses paniers composés restant vendus.
	 * Écrit en direct : la fiche d'un produit ne juge que son propre état, que ce test n'éprouve pas.
	 */
	private function withdrawProducts(): void {

		\product\Product::model()
			->whereStructure($this->getStructure($this->structureFirst))
			->whereProfile('NOT IN', \product\Product::COMPOSED)
			->update(['status' => \product\Product::INACTIVE]);

	}

	/** La formule retirée du contrat par le Lib, avec ses contenus. */
	private function removeLine(ContractProduct $eContractProduct): void {

		ContractProduct::model()
			->select(['contract' => ['status'], 'product' => ['name']])
			->get($eContractProduct);

		ContractProductLib::delete($eContractProduct);

	}

	private function input(Producer $eProducer, Distribution $eDistribution, array $content): array {

		return [
			'id' => $eProducer['producer']['id'],
			'producer' => $eProducer['id'],
			'distribution' => $eDistribution['id'],
			'content' => $content
		];

	}

	/** Les contenus écrits de la date, indexés par formule. */
	private function contents(Distribution $eDistribution): array {

		$contents = [];

		foreach(DistributionContent::model()->select(['contractProduct', 'content'])->whereDistribution($eDistribution)->getCollection() as $eDistributionContent) {
			$contents[$eDistributionContent['contractProduct']['id']] = $eDistributionContent['content'];
		}

		return $contents;

	}

	/** La date telle que la lecture du pli la prépare. */
	private function held(Producer $eProducer, Distribution $eDistribution): Distribution {

		$action = $this->executePageAction('amap/index:heldDeck', $this->input($eProducer, $eDistribution, []), 'GET');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eDistribution;

	}

	/** La date telle que la lecture du panneau la prépare. */
	private function panel(Producer $eProducer, Distribution $eDistribution): Distribution {

		$action = $this->executePageAction('amap/index:content', $this->input($eProducer, $eDistribution, []), 'GET');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eDistribution;

	}

	/** Le pli de la date tel que sa réponse ciblée le rend. */
	private function deckHtml(Producer $eProducer, Distribution $eDistribution, Contract $eContract = new Contract()): string {

		$action = $this->executePageAction('amap/index:heldDeck', $this->input($eProducer, $eDistribution, []) + ($eContract->empty() ? [] : ['contract' => $eContract['id']]), 'GET');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return new DistributionUi()->getHeldDeck($data->eProducer, $data->eDistribution, $data->eContract);

	}

	/** Le formulaire d'une composition neuve, rendu sous la requête qui l'ouvre : il y lit l'origine. */
	private function compositionForm(array $input): string {

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->executePageAction('selling/sale:create', $input, 'GET'));

		$getInitial = $_GET;
		$_GET = $input;

		try {
			return new \selling\SaleUi()->createComposition($data->e)->body;
		} finally {
			$_GET = $getInitial;
		}

	}

	/** La composition que poste le formulaire, avec un ingrédient à 2 €, et l'adresse où elle mène. */
	/** Un second contrat ouvert du producteur, sur les trois premières dates, qui vend le même produit composé. */
	private function contractWith(Contract $eContract, \product\Product $eProductComposite, \Collection $cDistribution): Contract {

		$this->connect(self::USER);

		$eContractSecond = $this->contract(
			$eContract['producer'],
			$this->getDeliveryDate($this->nth($cDistribution, 0)),
			$this->getDeliveryDate($this->nth($cDistribution, 2))
		);

		$this->line($eContractSecond, $eProductComposite, ContractProductLib::getByContract($eContract)->first()['catalog']);
		$this->open($eContractSecond);

		$this->connect($this->userProducer);

		return $eContractSecond;

	}

	private function createComposition(\product\Product $eProduct, string $deliveredAt, mixed $origin, ?int $originContract = NULL): ?string {

		$input = [
			'structure' => $eProduct['structure']['id'],
			'compositionOf' => $eProduct['id'],
			'deliveredAt' => $deliveredAt,
			'product' => [$this->product(2.0)['id']],
			'nature' => [\selling\Item::GOOD],
			'organic' => [\product\Product::NO],
			'qualities' => [[]],
			'name' => [''],
			'packaging' => [''],
			'locked' => [\selling\Item::PRICE],
			'unit' => [''],
			'unitPrice' => [2.0],
			'unitPriceDiscount' => [''],
			'number' => [3],
			'price' => [''],
			'vatRate' => [5.5]
		];

		if($origin !== NULL) {
			$input['origin'] = $origin;
		}

		if($originContract !== NULL) {
			$input['originContract'] = $originContract;
		}

		return $this->redirect($this->executePageAction('selling/sale:doCreate', $input))[1];

	}

	/** Le corps du panneau du contenu de la date. */
	private function panelHtml(Producer $eProducer, Distribution $eDistribution, Contract $eContract = new Contract()): string {

		$action = $this->executePageAction('amap/index:content', $this->input($eProducer, $eDistribution, []) + ($eContract->empty() ? [] : ['contract' => $eContract['id']]), 'GET');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return new DistributionContentUi()->update($data->eProducer, $data->eDistribution, $data->eDistributionHolder, $data->eContract)->body;

	}

	/** Ce que porte chaque lien vers le formulaire d'une composition neuve, dans l'ordre de l'écran. */
	private function compositionLinks(string $html): array {

		preg_match_all('/href="\/selling\/sale:create\?([^"]+)"/', $html, $matches);

		return array_map(function(string $query): array {
			parse_str(html_entity_decode($query), $parameters);
			return $parameters;
		}, $matches[1]);

	}

	/**
	 * Ce que la carte de l'adhérent lit pour sa formule à sa prochaine date : le texte écrit, et les
	 * noms des lignes de la composition.
	 */
	private function home(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): array {

		$cSubscription = SubscriptionLib::getRunningByAmapAndCustomer($eStructureAmap, $eCustomer);

		$eSubscriptionDistribution = SubscriptionDistributionLib::getHome($cSubscription, NULL)['cSubscriptionDistribution']->first();

		return [
			$eSubscriptionDistribution['eDistributionContent']->empty() ? NULL : $eSubscriptionDistribution['eDistributionContent']['content'],
			$eSubscriptionDistribution['subscription']['product']['cItemIngredient']->makeArray(fn(\selling\Item $eItem) => $eItem['name'])
		];

	}

	/** Le geste « Non » de l'interrupteur des quantités du panneau. */
	private function hideQuantities(Producer $eProducer, Distribution $eDistribution): array {

		return $this->executePage('amap/index:doUpdateContentQuantities', [
			'id' => $eProducer['producer']['id'],
			'producer' => $eProducer['id'],
			'distribution' => $eDistribution['id'],
			'contentQuantities' => 0
		]);

	}

	/** Le choix des quantités du producteur à chacune de ces dates, dans leur ordre. */
	private function quantities(Producer $eProducer, array $distributions): array {

		return array_map(fn(Distribution $eDistribution) => DistributionHolder::model()
			->select(['contentQuantities'])
			->whereProducer($eProducer)
			->whereDistribution($eDistribution)
			->get()['contentQuantities'], $distributions);

	}

	/**
	 * Un autre producteur de la même AMAP, qui livre cette date en cachant ses quantités : posé en
	 * direct, la structure de l'AMAP tenant lieu de la sienne, puisque seul son choix compte ici.
	 */
	private function hideByOtherProducer(\structure\Structure $eStructureAmap, Producer $eProducer, Distribution $eDistribution): void {

		$eProducerOther = new Producer([
			'amap' => $eStructureAmap,
			'producer' => $eStructureAmap,
			'user' => Producer::model()->select(['user'])->whereId($eProducer['id'])->get()['user']
		]);

		Producer::model()->insert($eProducerOther);

		$eDistributionHolderOther = new DistributionHolder([
			'distribution' => $eDistribution,
			'producer' => $eProducerOther,
			'contentQuantities' => FALSE
		]);

		DistributionHolder::model()->insert($eDistributionHolderOther);

	}

	/** La ligne de la carte de l'adhérent à sa prochaine date, telle que la carte et l'e-mail la lisent. */
	private function homeLine(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): SubscriptionDistribution {

		$cSubscription = SubscriptionLib::getRunningByAmapAndCustomer($eStructureAmap, $eCustomer);

		return SubscriptionDistributionLib::getHome($cSubscription, NULL)['cSubscriptionDistribution']->first();

	}

	/**
	 * Ce que le détail de la commande, côté adhérent, lit de chaque ligne composée qui garde ses
	 * ingrédients : montre-t-il leurs quantités. Lu comme `/commande/{id}` et `/local/commande/{id}`.
	 */
	private function orderQuantities(\selling\Sale $eSale): array {

		$cItem = \selling\ItemLib::getBySale($eSale, withIngredients: TRUE, public: TRUE);

		DistributionHolderLib::fillCompositionQuantitiesBySale($eSale, $cItem);

		return array_values($cItem->find(fn(\selling\Item $eItem) => $eItem['composition']->notEmpty())->makeArray(fn(\selling\Item $eItem) => $eItem['compositionQuantities']));

	}

	/** Les formules que la feuille lit dans le bloc du producteur. */
	private function sheetContent(Producer $eProducer, Distribution $eDistribution): \Collection {

		$eDistributionSheet = DistributionLib::getById($eDistribution['id']);
		$cProducer = new \Collection([$eProducer['id'] => $eProducer]);

		DistributionContentLib::fillSheet($eDistributionSheet, $cProducer);

		return $eProducer['cContractProductContent'];

	}

}
?>
