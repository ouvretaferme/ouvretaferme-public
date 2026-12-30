<?php
namespace amap;

/**
 * Ouvrir un contrat depuis ses premières marches, et ce que lit chacun de ceux qui l'ouvrent.
 *
 * Ce qui s'y prouve :
 * 1. la première marche propose de dupliquer les trois derniers contrats du producteur dans l'AMAP, sans
 *    brouillon ni contrat d'un autre producteur, chaque lien gardant son côté ;
 * 2. le conseil de la seconde marche nomme l'autre type par les mots de la première, et parle à son lecteur ;
 * 3. l'AMAP lit avant de créer le contrat que le producteur y ajoute les produits ;
 * 4. un contrat publié sans souscription mène à l'écriture aux adhérents qui en a le droit, et ne le demande pas
 *    au producteur ;
 * 5. un refus de publier et les règles de retrait parlent au producteur de lui, à l'AMAP du producteur.
 *
 * Lancement : dev/test package=amap file=ContractFirstSteps
 */
class ContractFirstStepsTest extends SubscriptionFixtureTest {

	public function testTheFirstStepOffersTheLastContracts(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eProducer, $cDistribution] = $this->heldScene();

		$this->assertFalse(str_contains($this->create($eProducer, Contract::PRODUCER), 'contract:duplicate'), 'sans contrat à reprendre, la marche en propose un');

		// Du plus ancien au plus récent : quatre contrats publiés, le premier archivé ensuite, et un brouillon.
		$contracts = [];

		foreach([0, 1, 2, 3, 4] as $position) {
			$contracts[$position] = $this->contract($eProducer, $this->getDeliveryDate($this->nth($cDistribution, $position)), $this->getDeliveryDate($this->nth($cDistribution, 5)));
		}

		// Sans build() : l'état se pose sans jouer la publication, que cette marche ne regarde pas.
		foreach([0 => Contract::OPEN, 1 => Contract::ARCHIVED, 2 => Contract::OPEN, 3 => Contract::OPEN] as $position => $status) {
			$this->tune($contracts[$position], ['status' => $status]);
		}

		$this->connect(self::USER);

		$eProducerOther = $this->link($this->structureSecond);
		$this->hold($eProducerOther, $cDistribution, $this->nth($cDistribution, 5));
		$eContractOther = $this->contract($eProducerOther, $this->getDeliveryDate($this->nth($cDistribution, 5)), $this->getDeliveryDate($this->nth($cDistribution, 5)));
		$this->tune($eContractOther, ['status' => Contract::OPEN]);

		$this->connect($this->userProducer);

		$expected = [$contracts[3]['id'], $contracts[2]['id'], $contracts[1]['id']];

		$this->assertEquals($expected, $this->duplicated($this->create($eProducer, Contract::PRODUCER), Contract::PRODUCER), 'le producteur ne se voit pas proposer ses trois derniers contrats');

		$this->connect(self::USER);

		$this->assertEquals($expected, $this->duplicated($this->create($eProducer, Contract::AMAP), Contract::AMAP), 'l\'AMAP ne se voit pas proposer les mêmes contrats, de son côté');

	}

	public function testTheAdviceSpeaksToItsReader(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eProducer] = $this->heldScene();

		$mine = $this->create($eProducer, Contract::PRODUCER, Contract::SEASON_BASKET);

		$this->assertTrue(str_contains($mine, 'Vous ne livrez pas à chaque distribution'), 'le conseil ne parle pas au producteur');
		$this->assertTrue(str_contains($mine, '« L\'adhérent compose sa commande »'), 'le conseil ne nomme pas l\'autre type par les mots de la première marche');
		$this->assertFalse(str_contains($mine, 'ajoute les produits'), 'le producteur lit que quelqu\'un d\'autre ajoute ses produits');
		$this->assertFalse(str_contains($this->create($eProducer, Contract::PRODUCER, Contract::ORDER_BY_DATE), 'ne livrez pas à chaque distribution'), 'la commande par date conseille de la choisir');

		$this->connect(self::USER);

		$theirs = $this->create($eProducer, Contract::AMAP, Contract::SEASON_BASKET);

		$this->assertFalse(str_contains($theirs, 'Vous ne livrez pas'), 'le conseil prend l\'AMAP pour le producteur');
		$this->assertTrue(str_contains($theirs, 'Le producteur ne livre pas à chaque distribution'), 'l\'AMAP ne lit plus le conseil');
		$this->assertTrue(str_contains($theirs, 'ajoute les produits'), 'l\'AMAP crée le contrat sans savoir qui y met les produits');

	}

	public function testAnOpenContractIsAnnouncedByWhoCanWrite(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract] = $this->scene();

		$path = '/'.$eContract['producer']['id'].'/contrats/'.$eContract['id'];
		$write = 'href="'.encode(CampaignUi::urlMembers($eStructureAmap)).'"';

		// La scène rend la main au producteur.
		$this->connect(self::USER);

		$amap = html_entity_decode($this->renderRoute('ferme/'.$eStructureAmap['id'].'/producteurs'.$path), ENT_QUOTES);

		$this->assertTrue(str_contains($amap, html_entity_decode($write, ENT_QUOTES)), 'l\'AMAP n\'a pas de quoi écrire à ses adhérents');
		$this->assertFalse(str_contains($amap, 'peut leur écrire'), 'l\'AMAP lit que le bureau peut écrire, au lieu de le faire');

		$this->connect($this->userProducer);

		$producer = html_entity_decode($this->renderRoute('ferme/'.$this->structureFirst.'/amap'.$path), ENT_QUOTES);

		$this->assertFalse(str_contains($producer, 'source='.\selling\Campaign::AMAP_MEMBER), 'le producteur a un lien vers des adhérents auxquels il ne peut pas écrire');
		$this->assertTrue(str_contains($producer, 'le bureau de l\'AMAP peut leur écrire'), 'le producteur ne lit pas qui peut prévenir les adhérents');
		$this->assertTrue(str_contains($producer, 'n\'annonce ce contrat aux adhérents'), 'la phrase se lit comme l\'ouverture d\'un compte');

	}

	/** Un minimum d'absences est exigé à la signature (`kept.absencesMin`), un maximum est permis. */
	public function testAMinimumOfAbsencesIsAsked(): void {

		$cases = [
			[1, NULL, 'demande au moins 1 absence'],
			[2, NULL, 'demande au moins 2 absences'],
			[2, 2, 'demande exactement 2 absences'],
			[1, 3, 'demande entre 1 et 3 absences'],
			[NULL, 2, 'permet au plus 2 absences']
		];

		foreach($cases as [$minimum, $maximum, $expected]) {

			$eContract = new Contract(['profile' => Contract::SEASON_BASKET, 'absencesMin' => $minimum, 'absencesMax' => $maximum]);

			foreach([8, 10] as $remaining) {

				$sentence = new \ReflectionMethod(SubscriptionUi::class, 'getDatesAnnouncement')->invoke(new SubscriptionUi(), $eContract, $remaining, NULL, NULL, 10, FALSE);

				$this->assertTrue(str_contains($sentence, 'et '.$expected.'.'), $remaining.' dates sur 10 : '.$sentence);

			}

		}

	}

	public function testTheProducerReadsAboutThemselves(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[, $eContract] = $this->scene();

		$eContract['distributionsPlanned'] = TRUE;

		// Un compte qui n'est membre que de l'AMAP : celui de la scène l'est aussi de la structure productrice.
		$this->connect($this->userEmployee);
		$eContract['producer']['producer'] = $this->getStructure($this->structureFirst);

		$refusal = fn(string $refused = Contract::PUBLISH_REFUSED_DISTRIBUTIONS): string => ContractUi::getPublishRefusal($eContract, $refused);
		$name = encode($eContract['producer']['producer']['name']);

		$this->assertTrue(str_starts_with($refusal(), $name.' ne livre aucune distribution'), 'l\'AMAP ne lit pas quel producteur ne livre rien : '.$refusal());
		$this->assertTrue(str_contains($refusal(Contract::PUBLISH_REFUSED_PERIOD), 'les distributions que '.$name.' livre'), 'l\'AMAP ne lit pas quel producteur livre les dates de la période');

		$this->connect($this->userProducer);

		// Le rattachement se relit sous le compte du producteur, dont dépendent ses droits.
		$eContract['producer']['producer'] = $this->getStructure($this->structureFirst);

		$this->assertTrue(str_starts_with($refusal(), 'Vous ne livrez aucune distribution'), 'le producteur se lit à la troisième personne : '.$refusal());

		$refusalPeriod = $refusal(Contract::PUBLISH_REFUSED_PERIOD);

		$this->assertTrue(str_contains($refusalPeriod, 'les distributions que vous livrez') and str_contains($refusalPeriod, $name) === FALSE, 'sans période, le producteur se lit à la troisième personne : '.$refusalPeriod);

		foreach([0, Producer::CUSTOMER, Producer::REFERENT, Producer::CUSTOMER | Producer::REFERENT] as $absenceBy) {

			$eProducer = new Producer([
				'id' => $eContract['producer']['id'],
				'amap' => $eContract['producer']['amap'],
				'producer' => $eContract['producer']['producer'],
				'absenceBy' => new \Set($absenceBy),
				'contentAnnouncedDays' => NULL
			]);

			$mine = html_entity_decode(ProducerUi::getDeliveryInherited($eProducer), ENT_QUOTES);
			$theirs = html_entity_decode(ProducerUi::getDeliveryInheritedByAmap($eProducer), ENT_QUOTES);

			$this->assertEquals(
				[TRUE, TRUE, FALSE],
				[str_contains($mine, '<dd>Vous'), str_contains($mine, 'Dès que vous l\'écrivez'), str_contains($mine, 'e producteur')],
				'le producteur lit ses règles comme celles d\'un autre, sous '.$absenceBy
			);
			$this->assertEquals(
				[TRUE, TRUE, FALSE],
				[str_contains($theirs, '<dd>Le producteur'), str_contains($theirs, 'Dès que le producteur l\'écrit'), preg_match('#\bvous\b#iu', $theirs) === 1],
				'l\'AMAP lit les règles du producteur comme les siennes, sous '.$absenceBy
			);

		}

	}

	/** Le producteur du décor et six distributions qu'il tient toutes, lu par lui. */
	private function heldScene(): array {

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);

		$this->configure($eStructureAmap);

		$this->shop($eStructureAmap);
		$this->point($eStructureAmap);
		$cDistribution = $this->season($eStructureAmap, 6);

		$eProducer = $this->link($this->structureFirst);

		$this->hold($eProducer, $cDistribution, ...array_map(fn(int $position) => $this->nth($cDistribution, $position), range(0, 5)));

		$this->connect($this->userProducer);

		return [$eStructureAmap, $eProducer, $cDistribution];

	}

	/** L'assistant de création de ce côté : sa première marche, ou la seconde sous un type. */
	private function create(Producer $eProducer, string $side, ?string $profile = NULL): string {

		$path = match($side) {
			Contract::PRODUCER => 'ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'],
			Contract::AMAP => 'ferme/'.$this->amap.'/producteurs/'.$eProducer['id']
		};

		$name = match($side) {
			Contract::PRODUCER => '/ferme/{id}/amap/{amap}/contrats/creer',
			Contract::AMAP => '/ferme/{id}/producteurs/{producer}/contrats/creer'
		};

		$this->forgetSeed();

		$html = html_entity_decode($this->renderView($path.'/contrats/creer', 'amap/contract', $name, $profile === NULL ? [] : ['profile' => $profile]), ENT_QUOTES);

		return str_replace("\u{A0}", ' ', $html);

	}

	/** Les contrats que la page propose de dupliquer, dans son ordre, liés de ce côté. */
	private function duplicated(string $html, string $side): array {

		preg_match_all('#href="/amap/contract:duplicate\?id=(\d+)'.($side === Contract::AMAP ? '&origin=amap' : '').'"#', $html, $matches);

		return array_map(intval(...), $matches[1]);

	}

}
