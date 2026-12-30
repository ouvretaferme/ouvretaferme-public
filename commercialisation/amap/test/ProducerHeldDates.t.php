<?php
namespace amap;

/**
 * Les dates que lit un producteur sur son écran, « Modifier mes dates » et l'onglet d'un contrat :
 * 1. répondre qu'il ne livre pas la date ajoutée par l'AMAP laissait la demande : seul le oui la
 *    fermait. Enregistrer sans elle la redemandait de même ;
 * 2. une réponse ne vaut que pour les dates montrées : une date ajoutée ensuite se demande ;
 * 3. une réponse sur un jour qui n'est pas à choisir s'écrivait, et taisait les ajouts à venir ;
 * 4. la demande suivait un calendrier d'un an, trois écrans plus bas au téléphone ;
 * 5. « Modifier mes dates » comptait les livraisons annulées et reportées, que le calendrier ne compte
 *    pas, et une date retenue ne disait pas pourquoi ;
 * 6. dans l'onglet du contrat, une livraison reportée se lisait comme une date servie ;
 * 7. « Reporter ma livraison » s'offrait sur une commande par date, que le panneau refuse toujours ;
 * 8. le bureau qui enregistrait les dates du producteur sans rien changer répondait à sa place, et la
 *    demande disparaissait de son écran sans qu'il l'ait lue ;
 * 9. le panneau d'annulation comptait 1 adhérent en tête et 2 prévenus, sans dire que le second partage
 *    le panier, et plaçait le bouton sous la liste entière.
 *
 * Décor : `SubscriptionFixtureTest`, dont la saison de huit semaines part à trente jours.
 *
 * Lancement : dev/test package=amap file=ProducerHeldDates
 */
class ProducerHeldDatesTest extends SubscriptionFixtureTest {

	public function testADeclinedDateIsNotAskedAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $cDistribution] = $this->addedScene(2);

		$html = $this->heldScreen($eProducer);

		$this->assertTrue(str_contains($html, 'De nouvelles distributions à choisir'), 'témoin : les deux dates ajoutées ne se demandent pas');
		$this->assertTrue(str_contains($html, 'Je n\'en livre aucune'), 'la demande n\'offre pas de répondre non');

		$this->assertEquals([\ReloadAction::class, NULL], $this->decline($eProducer, $this->nth($cDistribution, 7)), 'le producteur ne peut pas répondre non');

		$html = $this->heldScreen($eProducer);

		$this->assertFalse(str_contains($html, 'De nouvelles distributions à choisir'), 'la réponse laisse la demande');
		$this->assertTrue(str_contains($html, 'Modifier mes dates'), 'la réponse ferme le choix de ses dates');
		$this->assertEquals(6, DistributionHolderLib::getUpcomingByProducer($eProducer)->count(), 'répondre non change les dates tenues');

	}

	public function testSavingWithoutTheAddedDateAnswersIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $cDistribution] = $this->addedScene(1);

		$this->assertTrue(str_contains($this->heldScreen($eProducer), 'Une nouvelle distribution à choisir'), 'témoin : la date ajoutée ne se demande pas');

		$ids = $cDistribution->getIds();

		$this->assertEquals([\ReloadAction::class, NULL], $this->save($eProducer, $cDistribution, array_slice($ids, 0, 7), 'producer'), 'témoin : le panneau ne s\'enregistre pas sans la date ajoutée');

		$this->assertFalse(str_contains($this->heldScreen($eProducer), 'Une nouvelle distribution à choisir'), 'la date laissée décochée se redemande');

	}

	public function testTheBureauDoesNotAnswerForTheProducer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $cDistribution] = $this->addedScene(1);

		$ids = $cDistribution->getIds();

		$this->connect(self::USER);

		$this->assertEquals([\ReloadAction::class, NULL], $this->save($eProducer, $cDistribution, array_slice($ids, 0, 7), 'distributions'), 'témoin : le bureau n\'enregistre pas les dates du producteur');
		$this->assertEquals([\NotAllowedAction::class, 'canAnswerDates'], $this->decline($eProducer, $this->nth($cDistribution, 7)), 'le bureau répond « Je ne livre pas ce jour » à la place du producteur');

		$this->connect($this->userProducer);

		$this->assertTrue(str_contains($this->heldScreen($eProducer), 'Une nouvelle distribution à choisir'), 'le bureau enregistre, et la date n\'est plus demandée au producteur');

		// Cochée par le bureau, elle est tenue : il n'y a plus rien à demander
		$this->connect(self::USER);
		$this->save($eProducer, $cDistribution, $ids, 'distributions');

		$this->connect($this->userProducer);

		$this->assertFalse(str_contains($this->heldScreen($eProducer), 'Une nouvelle distribution à choisir'), 'la date que le bureau a cochée se demande encore');
		$this->assertEquals(8, DistributionHolderLib::getUpcomingByProducer($eProducer)->count(), 'témoin : le bureau n\'a pas coché la date');

	}

	public function testADateAddedAfterTheAnswerIsAsked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $cDistribution] = $this->addedScene(2);

		// L'écran ne montrait que la première quand il a répondu
		$this->assertEquals([\ReloadAction::class, NULL], $this->decline($eProducer, $this->nth($cDistribution, 6)));

		$this->assertTrue(str_contains($this->heldScreen($eProducer), 'Une nouvelle distribution à choisir'), 'une date ajoutée après la réponse ne se demande pas');

	}

	public function testOnlyAnAddedDateIsAnswered(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $cDistribution] = $this->addedScene(2);

		foreach(['', '2099-01-01', $this->getDeliveryDate($this->nth($cDistribution, 0))] as $date) {
			$this->assertEquals(
				[\FailAction::class, 'Producer::datesAnsweredAt.added'],
				$this->executePage('amap/producer:doDeclineDates', ['id' => $eProducer['id'], 'datesAnsweredAt' => $date]),
				'une réponse sur le jour « '.$date.' » est acceptée'
			);
		}

		$this->assertTrue(str_contains($this->heldScreen($eProducer), 'De nouvelles distributions à choisir'), 'un jour refusé tait la demande');

		$this->connect($this->userEmployee);

		$this->assertEquals(\NotExistsAction::class, $this->decline($eProducer, $this->nth($cDistribution, 7))[0], 'un compte sans rôle chez le producteur répond à sa place');

	}

	public function testTheAddedDatesComeBeforeTheCalendar(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $cDistribution] = $this->addedScene(2);

		$html = $this->heldScreen($eProducer);

		$added = strpos($html, 'De nouvelles distributions à choisir');
		$calendar = strpos($html, 'Calendrier');

		$this->assertTrue($added !== FALSE and $calendar !== FALSE, 'témoin : la demande ou le calendrier manque');
		$this->assertTrue($added < $calendar, 'la demande suit le calendrier');

		$this->assertTrue(
			str_contains($this->renderRoute('ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id']), 'post-dates-answered-at="'.$this->getDeliveryDate($cDistribution->last()).'"'),
			'le bouton ne répond pas pour la dernière des dates demandées'
		);

	}

	public function testThePanelCountsTheDatesOfTheCalendar(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $cDistribution] = $this->withdrawnScene();

		$eProducer = $this->producer($eContract);

		$this->assertTrue(str_contains($this->heldScreen($eProducer), 'Calendrier 6'), 'témoin : le calendrier ne compte pas six dates');

		$data = $this->viewData('amap/producer:updateHolder', ['id' => $eProducer['id'], 'origin' => 'producer']);
		$html = new DistributionUi()->updateHolder($data->e, $data->calendar, 'producer')->body;

		$this->assertTrue(str_contains($this->text($html), '6 distributions choisies sur 8'), 'le panneau ne compte pas les dates du calendrier');
		$this->assertEquals(2, substr_count($html, 'util-date-skipped'), 'la livraison reportée et l\'annulée ne sont pas barrées comme au calendrier');
		$this->assertEquals([6, 6], $this->boxes($html), 'les cases cochées ne sont pas celles que le titre compte');
		$this->assertTrue(str_contains($this->text($html), 'Vous ne pouvez plus retirer une date où un adhérent ou un client est engagé.'), 'une date retenue ne dit pas pourquoi');

		// Personne d'engagé : rien n'est retenu, et la phrase n'a plus d'objet
		SubscriptionDistribution::model()->whereDistribution('IN', $cDistribution)->delete();

		$data = $this->viewData('amap/producer:updateHolder', ['id' => $eProducer['id'], 'origin' => 'producer']);

		$this->assertFalse(str_contains($this->text(new DistributionUi()->updateHolder($data->e, $data->calendar, 'producer')->body), 'Vous ne pouvez plus retirer'), 'la phrase reste sans date retenue');

	}

	public function testTheContractTabSaysThePostponement(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $cDistribution] = $this->withdrawnScene();

		$url = 'ferme/'.$eContract['producer']['producer']['id'].'/amap/'.$eContract['producer']['id'].'/contrats/'.$eContract['id'].'/distributions';
		$to = $this->sentence($this->nth($cDistribution, 4));

		$html = $this->renderRoute($url);

		$this->assertTrue(str_contains($this->text($html), 'Livraison reportée au '.$to), 'l\'onglet du contrat ne dit pas le report');
		$this->assertTrue(str_contains($this->text($html), 'Livraison annulée'), 'témoin : l\'onglet du contrat ne dit pas l\'annulation');

		$title = DistributionUi::getDistributionTitle($this->withYear($this->nth($cDistribution, 2)));

		$this->assertTrue(str_contains(html_entity_decode($html, ENT_QUOTES), '<span class="util-strikethrough amap-contract-date-struck">'.$title.'</span>'), 'la date reportée n\'est pas barrée');

		// L'écran dit d'abord la date annulée, et ne montrerait pas qu'elle se lit aussi reportée.
		$this->assertEquals(
			[$this->nth($cDistribution, 2)['id']],
			array_values($this->viewData($url)->eContract['cDistributionSeason']->find(fn(Distribution $eDistribution) => $eDistribution['isPostponed'])->getIds()),
			'une livraison annulée se lit comme un report'
		);

	}

	public function testAnOrderIsNotPostponable(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomer = $this->customer($eStructureAmap, 'Inès');
		$this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);

		$html = $this->heldScreen($this->producer($eContract));

		$this->assertTrue(str_contains($html, 'Reporter ma livraison'), 'témoin : une saison de paniers ne se reporte pas');

		$this->tune($eContract, ['profile' => Contract::ORDER_BY_DATE]);

		$html = $this->heldScreen($this->producer($eContract));

		$this->assertFalse(str_contains($html, 'Reporter ma livraison'), 'le report s\'offre sur une commande par date');
		$this->assertTrue(str_contains($html, 'Annuler ma livraison'), 'l\'annulation part avec le report');

	}

	public function testTheCancelPanelSaysWhoElseIsNotified(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(3);

		$subscriptions = [];

		foreach(['Joachim', 'Maelle', 'Clarisse'] as $firstName) {
			$customers[$firstName] = $this->customer($eStructureAmap, $firstName, email: 'zzheld.'.strtolower($firstName).'@example.org');
		}

		foreach(['Joachim', 'Maelle'] as $firstName) {
			$subscriptions[$firstName] = $this->engage($eStructureAmap, $eContract, $customers[$firstName], $eProduct, $ePoint, $cDistribution);
		}

		$this->connect($this->userProducer);

		$route = ['id' => $eContract['producer']['producer']['id'], 'producer' => $eContract['producer']['id'], 'distribution' => $this->nth($cDistribution, 0)['id']];

		$panel = function() use($route): \Panel {
			$data = $this->viewData('amap/index:cancelDelivery', $route);
			return new DistributionHolderUi()->cancel($data->eDistributionHolder);
		};

		$this->assertTrue(str_contains($this->text($panel()->body), '2 adhérents et le bureau de l\'AMAP reçoivent un e-mail.'), 'témoin : sans partage, le panneau ne dit pas deux adhérents');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doUpdateSecond', [
			'id' => $subscriptions['Joachim']['id'],
			'customerSecond' => $customers['Clarisse']['id'],
			'secondPickup' => Subscription::EITHER
		]), 'témoin : le second adhérent n\'est pas désigné');

		$panelShared = $panel();
		$body = $this->text($panelShared->body);

		$this->assertTrue(str_contains($panelShared->subTitle, '2 adhérents'), 'témoin : le sous-titre ne compte pas les deux paniers');
		$this->assertTrue(str_contains($body, '3 adhérents (dont 1 second adhérent) et le bureau de l\'AMAP reçoivent un e-mail.'), 'le panneau ne dit pas qui est le troisième prévenu');

		// La liste se replie sur son total, le choix et le bouton la suivent sans la dérouler
		$this->assertTrue(str_contains($body, 'Montants déduits '.$this->text(\util\TextUi::money(7.0)).' au total'), 'la conséquence ne se lit pas sans ouvrir la liste');
		$this->assertEquals(0, substr_count($panelShared->body, 'class="util-fold util-fold-open'), 'la liste s\'ouvre d\'office');

		// Au bureau, la même date
		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:cancel', ['id' => $this->nth($cDistribution, 0)['id']]);
		$html = $this->text(new DistributionUi()->cancel($data->e, $data->cSubscriptionDistributionDeducted, $data->amountDeducted, $data->cSubscriptionDistributionFollowing)->body);

		$this->assertTrue(str_contains($html, 'les 3 adhérents (dont 1 second adhérent) et le producteur par e-mail'), 'le bureau ne lit pas qui est le troisième prévenu');

	}

	/** Le producteur tient les premières dates de la saison, et l'AMAP en a ajouté `$added` à la fin. */
	private function addedScene(int $added): array {

		$this->connect(self::USER);

		[, $eContract, , , $cDistribution] = $this->scene();

		$eProducer = $this->producer($eContract);

		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution('IN', $cDistribution->slice(8 - $added, $added))
			->delete();

		$this->connect($this->userProducer);

		return [$this->producer($eContract), $cDistribution];

	}

	/** Huit dates engagées, dont le producteur a reporté la troisième sur la cinquième et annulé la septième. */
	private function withdrawnScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Inès'), $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);

		$route = ['id' => $eContract['producer']['producer']['id'], 'producer' => $eContract['producer']['id'], 'message' => ''];

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/index:doPostponeDelivery', $route + ['distribution' => $this->nth($cDistribution, 2)['id'], 'postponedTo' => $this->nth($cDistribution, 4)['id']]), 'témoin : la livraison n\'est pas reportée');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/index:doCancelDelivery', $route + ['distribution' => $this->nth($cDistribution, 1)['id']]), 'témoin : la livraison n\'est pas annulée');

		return [ContractLib::getById($eContract['id']), $cDistribution];

	}

	private function save(Producer $eProducer, \Collection $cDistribution, array $distributions, string $origin): array {

		return $this->executePage('amap/producer:doUpdateHolder', [
			'id' => $eProducer['id'],
			'origin' => $origin,
			'datesFrequency' => '',
			'datesStartAt' => $this->getDeliveryDate($this->nth($cDistribution, 0)),
			'datesEndAt' => $this->getDeliveryDate($this->nth($cDistribution, 7)),
			'distributions' => $distributions,
			'distributionsOpen' => $cDistribution->getIds()
		]);

	}

	private function decline(Producer $eProducer, Distribution $eDistribution): array {
		return $this->executePage('amap/producer:doDeclineDates', ['id' => $eProducer['id'], 'datesAnsweredAt' => $this->getDeliveryDate($eDistribution)]);
	}

	/** L'écran du producteur, relu sans la mémoire de ses AMAP que tient le processus. */
	private function heldScreen(Producer $eProducer): string {

		$this->forgetSeed();

		return $this->text($this->renderRoute('ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id']));

	}

	/** Les dates que le panneau laisse cocher, et combien le sont. */
	private function boxes(string $html): array {

		preg_match_all('/<input[^>]*name="distributions\[\]"[^>]*>/', $html, $matches);

		return [count($matches[0]), count(array_filter($matches[0], fn(string $input) => str_contains($input, ' checked')))];

	}

	private function withYear(Distribution $eDistribution): Distribution {

		DistributionLib::fillWithYear(new \Collection([$eDistribution['id'] => $eDistribution]));

		return $eDistribution;

	}

	private function sentence(Distribution $eDistribution): string {
		return lcfirst(DistributionUi::getDistributionTitle($this->withYear($eDistribution)));
	}

	private function text(string $html): string {
		return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES)));
	}

}
?>
