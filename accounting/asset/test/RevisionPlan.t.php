<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Un plan d'amortissement révisé repart de la valeur nette comptable sur la durée qui reste.
 *
 * C'est la règle du PCG, prospective : les exercices déjà dotés ne bougent pas, la révision ouvre un
 * segment dont la base est la VNC à sa date. Le livret de clôture AFOCG demande justement de
 * vérifier chaque année que les durées restent cohérentes avec la durée de vie du matériel — avant
 * ce chantier, faire ce geste produisait un plan faux sans que rien ne le signale : le taux changeait
 * mais s'appliquait toujours à la valeur d'origine.
 *
 * Les révisions sont posées en mémoire plutôt qu'en base : c'est le moteur qu'on teste ici, pas le
 * chargement de la collection.
 *
 * Lancement : dev/test package=asset file=RevisionPlan
 */
class RevisionPlanTest extends AssetFixtureTest {

	use \structure\PageReplayFixture;

	private const VALUE = 1200.0;

	/** Les dotations de 2024 et 2025, telles qu'elles seraient en comptabilité après deux clôtures. */
	private function cAmortizationBooked(): \Collection {

		$cAmortization = new \Collection();

		foreach(['2024-12-31', '2025-12-31'] as $date) {
			$cAmortization->append(new Amortization(['date' => $date, 'type' => Amortization::ECONOMIC, 'amount' => 300.0]));
		}

		return $cAmortization;

	}

	private function eAsset(\Collection $cRevision, int $duration = 48): Asset {

		return new Asset([
			'accountLabel' => '21540000',
			'accountNumber' => '215',
			'value' => self::VALUE,
			'residualValue' => 0.0,
			'economicMode' => Asset::LINEAR,
			'economicDuration' => $duration,
			'economicDurationScale' => 'month',
			'fiscalMode' => Asset::LINEAR,
			'fiscalDuration' => $duration,
			'fiscalDurationScale' => 'month',
			'acquisitionDate' => '2024-01-01',
			'startDate' => '2024-01-01',
			'resumeDate' => NULL,
			'endedDate' => NULL,
			'isExcess' => FALSE,
			'cAmortization' => $this->cAmortizationBooked(),
			'cRevision' => $cRevision,
		]);

	}

	/**
	 * Une fiche linéaire en cours, mise en service le 1er janvier 2024, posée en base par le test :
	 * les révisions et la saisie d'une fiche se contrôlent contre une fiche qui existe.
	 */
	private function createLinearAsset(int $duration = 48): Asset {

		return self::asset(\financialYear\FinancialYearLib::getCurrentOpenFinancialYear(), [
			'value' => self::VALUE,
			'description' => 'TEST révision',
			'acquisitionDate' => '2024-01-01',
			'startDate' => '2024-01-01',
			'economicDuration' => $duration,
			'fiscalDuration' => $duration,
		], enteredBeforeResumeRule: TRUE);

	}

	/** Les codes d'un refus, dans l'ordre : un refus par un autre contrôle que l'attendu se voit. */
	private function getCodes(\FailWatch $fw): array {
		return array_column($fw->get(), 1);
	}

	/** Une révision au 1er janvier 2026 : 600 € restent à amortir à cette date. */
	private function cRevision(int $durationNew, string $type = Revision::DURATION): \Collection {

		return new \Collection([
			new Revision([
				'type' => $type,
				'depreciation' => new Depreciation(),
				'date' => '2026-01-01',
				'amortizableBase' => 600.0,
				'durationOld' => 48,
				'durationNew' => $durationNew,
			]),
		]);

	}

	/**
	 * Une fiche telle qu'elle est après une révision de durée : la fiche porte la durée COURANTE,
	 * c'est la révision qui garde la trace de l'ancienne. Construire l'inverse — la fiche restée à
	 * sa durée d'origine — rendrait le test aveugle au calcul du taux du premier segment.
	 */
	private function eAssetRevised(int $durationNew, string $type = Revision::DURATION): Asset {

		return $this->eAsset($this->cRevision($durationNew, $type), $durationNew);

	}

	/** La base et le taux de chaque exercice, indexés par année. */
	private function baseAndRate(Asset $eAsset): array {

		$lines = [];

		foreach(AmortizationLib::computeTable($eAsset) as $period) {
			$lines[mb_substr($period['financialYear']['startDate'], 0, 4)] = [round($period['base'], 2), round($period['rate'], 2)];
		}

		return $lines;

	}

	/** Les dotations du plan, indexées par année d'exercice. */
	private function dotations(Asset $eAsset): array {

		$dotations = [];

		foreach(AmortizationLib::computeTable($eAsset) as $period) {
			$dotations[mb_substr($period['financialYear']['startDate'], 0, 4)] = $period['amortizationValue'];
		}

		return $dotations;

	}

	public function testWithoutRevisionNothingChanges(): void {

		$dotations = $this->dotations($this->eAsset(new \Collection()));

		$this->assertEquals(
			['2024' => 300.0, '2025' => 300.0, '2026' => 300.0, '2027' => 300.0],
			$dotations,
			'sans révision, le plan reste celui d\'avant le chantier'
		);

	}

	/** 600 € restants sur 48 mois de durée résiduelle : 150 € par an de 2026 à 2029. */
	public function testDurationExtended(): void {

		$dotations = $this->dotations($this->eAssetRevised(72));

		$this->assertEquals(300.0, $dotations['2024'] ?? NULL, '2024 est doté et clos, il ne bouge pas');
		$this->assertEquals(300.0, $dotations['2025'] ?? NULL, '2025 non plus');

		$this->assertEquals(
			['2026' => 150.0, '2027' => 150.0, '2028' => 150.0, '2029' => 150.0],
			array_diff_key($dotations, ['2024' => 0, '2025' => 0]),
			'la VNC s\'étale sur les 48 mois qui restent'
		);

	}

	/** 600 € restants sur 12 mois : tout sur 2026. */
	public function testDurationShortened(): void {

		$dotations = $this->dotations($this->eAssetRevised(36));

		$this->assertEquals(600.0, $dotations['2026'] ?? NULL, 'la VNC entière sur le dernier exercice');
		$this->assertEquals(FALSE, array_key_exists('2027', $dotations), 'et plus rien après');

	}

	/**
	 * Une durée ramenée sous le temps déjà écoulé — 12 mois alors que 24 ont couru — ne peut pas
	 * donner une durée résiduelle négative : le bien se solde sur l'exercice de la décision.
	 */
	public function testDurationShorterThanElapsedTime(): void {

		$dotations = $this->dotations($this->eAssetRevised(12));

		$this->assertEquals(600.0, $dotations['2026'] ?? NULL, 'le solde tombe sur l\'exercice de la révision');
		$this->assertEquals(FALSE, array_key_exists('2027', $dotations), 'et rien ne déborde après');

	}

	/**
	 * Un exercice clos ne change pas, et cela vaut pour toute la ligne — pas seulement sa dotation.
	 * Le taux du premier segment est celui qui s'appliquait avant la révision, repris de durationOld :
	 * sans ça, réviser une durée réécrit rétroactivement le taux des exercices déjà dotés, qui
	 * annoncent alors une annuité que leur propre dotation contredit.
	 */
	public function testClosedYearsKeepTheirBaseAndRate(): void {

		$before = $this->baseAndRate($this->eAsset(new \Collection()));
		$after = $this->baseAndRate($this->eAssetRevised(72));

		$this->assertEquals($before['2024'], $after['2024'] ?? NULL, '2024 garde sa base et son taux');
		$this->assertEquals($before['2025'], $after['2025'] ?? NULL, '2025 aussi');

		$this->assertEquals([self::VALUE, 25.0], $after['2025'], 'soit 1 200 € au taux de la durée d\'origine');
		$this->assertEquals([600.0, 25.0], $after['2026'] ?? NULL, 'et le segment suivant a sa propre base');

	}

	/**
	 * Le cas limite : une durée ramenée exactement au temps déjà écoulé, 24 mois pour 24 mois courus.
	 * La durée résiduelle vaut alors zéro, et le taux se calcule en divisant par elle — sans le
	 * plancher à un mois, c'est une DivisionByZeroError et la fiche ne s'affiche plus du tout.
	 */
	public function testDurationExactlyAtElapsedTime(): void {

		$dotations = $this->dotations($this->eAssetRevised(24));

		$this->assertEquals(600.0, $dotations['2026'] ?? NULL, 'le solde tombe sur l\'exercice de la révision');
		$this->assertEquals(FALSE, array_key_exists('2027', $dotations), 'et rien après');

	}

	/**
	 * Une révision de valeur ne touche pas la durée : la base change, la durée résiduelle reste
	 * celle du plan d'origine. 600 € sur les 24 mois qui restent, soit 300 € par an.
	 */
	public function testValueRevisionKeepsTheDuration(): void {

		$dotations = $this->dotations($this->eAssetRevised(48, Revision::VALUE));

		$this->assertEquals(300.0, $dotations['2026'] ?? NULL, '2026 garde le rythme de la durée d\'origine');
		$this->assertEquals(300.0, $dotations['2027'] ?? NULL, '2027 aussi');
		$this->assertEquals(FALSE, array_key_exists('2028', $dotations), 'et le plan se ferme à la durée prévue');

	}

	/**
	 * La date d'une révision doit tomber sur le premier jour d'un exercice ouvert. Sans cette
	 * contrainte, la base enregistrée — la VNC à l'ouverture — s'étale sur une durée résiduelle
	 * comptée jusqu'à la date de la révision : les deux bouts du calcul ne parlent plus de la même
	 * date, et le taux sort faux sans que rien ne le signale.
	 */
	public function testRevisionDateMustOpenAFinancialYear(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ouvert courant sur la structure de référence #'.static::STRUCTURE);
		}

		$eAsset = $this->createLinearAsset();

		// Le callback lit l'exercice du contexte, que StructureLib::load() pose sur le web : en test
		// il faut le poser à la main, sans quoi on vérifierait l'absence de contexte, pas la règle.
		\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYear;

		$values = [
			'asset' => $eAsset['id'],
			'type' => Revision::DURATION,
			'financialYear' => $eFinancialYear['id'],
			'amortizableBase' => 1000.0,
			'durationOld' => 60,
			'durationNew' => 72,
		];

		$properties = array_merge(array_keys($values), ['date']);

		// Le premier jour de l'exercice ouvert : accepté.
		$fw = new \FailWatch();
		new Revision()->build($properties, $values + ['date' => $eFinancialYear['startDate']]);
		$this->assertEquals(TRUE, $fw->ok(), 'le premier jour d\'un exercice ouvert est accepté');

		// Un jour quelconque du même exercice : refusé.
		$fwMidYear = new \FailWatch();
		new Revision()->build($properties, $values + ['date' => $eFinancialYear['endDate']]);
		$this->assertEquals(['Revision::date.inconsistent'], $this->getCodes($fwMidYear), 'une date en cours d\'exercice est refusée');

	}

	/**
	 * Réviser une durée met à jour la fiche, et pas seulement la durée : AssetLib::update() recalcule
	 * la date de fin d'amortissement et le caractère dérogatoire sur l'élément, mais n'enregistre que
	 * les propriétés qu'on lui nomme. Les omettre laisse en base une date de fin calculée sur
	 * l'ancienne durée — invisible sur la fiche, qui recalcule le plan, mais fausse partout où la
	 * date de fin est lue telle quelle.
	 */
	public function testRevisingUpdatesTheEndDate(): void {

		$eAsset = $this->createLinearAsset();

		$endDateBefore = $eAsset['endDate'];

		$eAsset['economicDuration'] = (int)$eAsset['economicDuration'] + 12;
		$eAsset['fiscalDuration'] = (int)$eAsset['fiscalDuration'] + 12;

		AssetLib::update($eAsset, ['economicDuration', 'fiscalDuration', 'endDate', 'isExcess']);

		$eAssetReloaded = AssetLib::getById($eAsset['id']);

		$this->assertDiffer($endDateBefore, $eAssetReloaded['endDate'], 'la date de fin suit la nouvelle durée');
		$this->assertEquals(
			date('Y-m-d', strtotime($endDateBefore.' + 1 YEAR')),
			$eAssetReloaded['endDate'],
			'et vaut exactement douze mois de plus'
		);

	}

	/**
	 * Une durée démesurée est refusée. L'enjeu n'est pas la justesse du calcul — il reste exact — mais
	 * le volume : le plan compte une ligne par exercice, et 25 000 mois en produisent 2 084, qui
	 * s'affichent sur la fiche, le registre, le PDF et le CSV. La borne est celle du barème embarqué
	 * du produit, cinquante ans.
	 */
	public function testDurationIsBounded(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		$eAsset = $this->createLinearAsset();

		\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYear;

		$values = [
			'asset' => $eAsset['id'],
			'type' => Revision::DURATION,
			'date' => $eFinancialYear['startDate'],
			'financialYear' => $eFinancialYear['id'],
			'amortizableBase' => 1000.0,
			'durationOld' => 60,
		];

		$properties = array_merge(array_keys($values), ['durationNew']);

		foreach([1, AssetSetting::AMORTIZATION_DURATION_MAX] as $duration) {
			$fw = new \FailWatch();
			new Revision()->build($properties, $values + ['durationNew' => $duration]);
			$this->assertEquals(TRUE, $fw->ok(), $duration.' mois est accepté');
		}

		foreach([0, AssetSetting::AMORTIZATION_DURATION_MAX + 1, 25000] as $duration) {
			$fw = new \FailWatch();
			new Revision()->build($properties, $values + ['durationNew' => $duration]);
			$this->assertEquals(['Revision::durationNew.check'], $this->getCodes($fw), $duration.' mois est refusé');
		}

	}

	/**
	 * La même borne à la création : rien n'empêchait de saisir 25 000 mois directement sur une fiche
	 * neuve, sans passer par une révision. La durée est convertie en mois par l'étape
	 * addAfterCast('months') avant le contrôle, donc la borne vaut aussi bien pour une saisie en années.
	 */
	public function testCreationDurationIsBounded(): void {

		$eAsset = $this->createLinearAsset();

		$values = [
			'accountNumber' => $eAsset['accountNumber'],
			'accountLabel' => $eAsset['accountLabel'],
			'value' => 1000.0,
			'residualValue' => 0.0,
			'economicMode' => Asset::LINEAR,
			'acquisitionDate' => $eAsset['acquisitionDate'],
			'startDate' => $eAsset['startDate'],
		];

		$properties = array_merge(array_keys($values), ['economicDuration']);

		foreach([['month', 600, []], ['month', 601, ['Asset::economicDuration.tooLong']], ['month', 25000, ['Asset::economicDuration.tooLong']], ['year', 50, []], ['year', 51, ['Asset::economicDuration.tooLong']]] as [$scale, $duration, $expected]) {

			$fw = new \FailWatch();

			new Asset()->build(
				$properties,
				$values + ['economicDuration' => $duration, 'economicDurationScale' => $scale]
			);

			$this->assertEquals($expected, $this->getCodes($fw), $duration.' '.$scale.($expected === [] ? ' est accepté' : ' est refusé'));

		}

	}

	/**
	 * acceptRevise() centralise la règle : il faut un plan, et qu'il reste quelque chose dessus.
	 * Une fiche soldée, sortie ou sans amortissement ne se révise pas — la base serait nulle ou la
	 * durée résiduelle sans objet.
	 */
	public function testAcceptRevise(): void {

		$eAssetBase = $this->createLinearAsset();

		$this->assertEquals(TRUE, $eAssetBase->acceptRevise(), 'une immobilisation linéaire en cours se révise');

		$eAssetDegressive = clone $eAssetBase;
		$eAssetDegressive['economicMode'] = Asset::DEGRESSIVE;
		$this->assertEquals(TRUE, $eAssetDegressive->acceptRevise(), 'une dégressive aussi, depuis que son moteur lit les révisions');

		$eAssetWithout = clone $eAssetBase;
		$eAssetWithout['economicMode'] = Asset::WITHOUT;
		$this->assertEquals(FALSE, $eAssetWithout->acceptRevise(), 'une fiche sans amortissement non plus');

		$eAssetSold = clone $eAssetBase;
		$eAssetSold['status'] = Asset::SOLD;
		$this->assertEquals(FALSE, $eAssetSold->acceptRevise(), 'ni une immobilisation cédée');

		// Entièrement amortie : la base amortissable est déjà couverte par les dotations.
		$eAssetEnded = clone $eAssetBase;
		$eAssetEnded['cAmortization'] = new \Collection([
			new Amortization(['date' => '2024-12-31', 'type' => Amortization::ECONOMIC, 'amount' => 300.0]),
			new Amortization(['date' => '2025-12-31', 'type' => Amortization::ECONOMIC, 'amount' => 900.0]),
		]);
		$this->assertEquals(FALSE, $eAssetEnded->acceptRevise(), 'ni une immobilisation entièrement amortie');

		$eAssetAlmostEnded = clone $eAssetBase;
		$eAssetAlmostEnded['cAmortization'] = new \Collection([
			new Amortization(['date' => '2024-12-31', 'type' => Amortization::ECONOMIC, 'amount' => 300.0]),
			new Amortization(['date' => '2025-12-31', 'type' => Amortization::ECONOMIC, 'amount' => 899.99]),
		]);
		$this->assertEquals(TRUE, $eAssetAlmostEnded->acceptRevise(), 'un centime restant se révise encore');

	}

	/**
	 * Ce que le formulaire envoie ne doit jamais écraser ce que le serveur calcule. La date porte au
	 * premier jour de l'exercice courant et la base est ce qui reste à amortir à cette date : un POST
	 * forgé qui les porte doit rester sans effet. La page est jouée telle qu'elle reçoit l'envoi, et
	 * la révision relue en base.
	 */
	public function testPostCannotOverrideServerValues(): void {

		if($this->requireUser() === FALSE) {
			return;
		}

		$eAsset = $this->createLinearAsset();

		$input = [
			'structure' => $this->eStructure['id'],
			'asset' => $eAsset['id'],
			'durationNew' => 72,
			'reason' => 'test',
			// Ce que le formulaire ne porte pas, et qu'un envoi forgé tente de poser.
			'type' => Revision::DEPRECIATION,
			'date' => '2020-01-01',
			'amortizableBase' => 99999.99,
			'durationOld' => 12,
		];

		// L'exercice de la révision est celui que l'écran montre, choisi dans l'adresse comme le fait le sélecteur d'exercice.
		// Un exercice ouvert autre que celui du jour : celui du jour, la page le prendrait aussi en ignorant le choix.
		$eFinancialYearCurrent = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		$eFinancialYear = \financialYear\FinancialYearLib::getOpenFinancialYears()->find(fn($e) => $e->is($eFinancialYearCurrent) === FALSE, limit: 1, default: new \financialYear\FinancialYear());

		if($this->assertDecorPresent($eFinancialYear->notEmpty(), 'un second exercice ouvert, autre que celui du jour') === FALSE) {
			return;
		}

		$thrown = $this->replayPage('asset/revision', 'doCreate', 'POST', $this->getUser(), $input, address: ['financialYear' => $eFinancialYear['id']]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'la révision est acceptée : '.$this->describeThrown($thrown));

		$cRevision = Revision::model()
			->select(Revision::getSelection())
			->whereAsset($eAsset)
			->getCollection();

		if($this->assertEquals(1, $cRevision->count(), 'une révision est écrite') === FALSE) {
			return;
		}

		$eRevision = $cRevision->first();

		$this->assertTrue($eRevision['financialYear']->is($eFinancialYear), 'la révision porte sur l\'exercice que l\'écran montre');
		$this->assertEquals($eFinancialYear['startDate'], $eRevision['date'], 'la date reste celle du serveur');
		$this->assertEquals(Revision::DURATION, $eRevision['type'], 'le type aussi');
		$this->assertEquals(48, (int)$eRevision['durationOld'], 'la durée d\'origine est celle de la fiche');

		// 1 200 € amortis sur 48 mois depuis 2024, soit 300 € par exercice écoulé.
		$yearsElapsed = (int)substr($eFinancialYear['startDate'], 0, 4) - 2024;
		$this->assertEquals(self::VALUE - 300.0 * $yearsElapsed, (float)$eRevision['amortizableBase'], 'et la base ce qui reste à amortir');

		$this->assertEquals(72, (int)$eRevision['durationNew'], 'la durée vient du formulaire');
		$this->assertEquals('test', $eRevision['reason'], 'et le motif');
		$this->assertEquals(72, (int)AssetLib::getById($eAsset['id'])['economicDuration'], 'la fiche porte la nouvelle durée');

	}

	/**
	 * La base figée à la révision est la valeur nette comptable à l'ouverture de l'exercice — TOUTE
	 * la valeur nette, pas seulement ce que les dotations enregistrées en disent. Deux cas la font
	 * diverger : une fiche reprise, dont le cumul d'antériorité vit dans economicAmortization et non
	 * dans des dotations ; et un exercice antérieur encore ouvert, dont la dotation n'est pas encore
	 * écrite. Dans les deux cas, la lire sur le plan théorique donne la bonne valeur, puisque le plan
	 * porte la reprise et les annuités calculées.
	 *
	 * Mesuré avant correction : une fiche reprise à 400 € rendait 1 200 au lieu de 800 — et la
	 * structure mesurée compte 102 fiches reprises révisables en production.
	 */
	public function testAmortizableBaseAtHonorsResumedAmount(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

		$eAssetResumed = new Asset([
			'accountLabel' => '21540000', 'accountNumber' => '215',
			'value' => 1200.0, 'residualValue' => 0.0,
			'economicMode' => Asset::LINEAR, 'economicDuration' => 36, 'economicDurationScale' => 'month',
			'fiscalMode' => Asset::LINEAR, 'fiscalDuration' => 36, 'fiscalDurationScale' => 'month',
			'acquisitionDate' => '2024-01-01', 'startDate' => '2024-01-01',
			'resumeDate' => $eFinancialYear['startDate'],
			'economicAmortization' => 400.0, 'reintegratedAmortization' => 0.0,
			'endedDate' => NULL, 'isExcess' => FALSE,
			'cAmortization' => new \Collection(), 'cRevision' => new \Collection(),
		]);

		$this->assertEquals(800.0, RevisionLib::getAmortizableBaseAt($eAssetResumed, $eFinancialYear), 'le cumul repris est déduit de la base');

	}

	/** Le pendant : un exercice antérieur non encore doté compte pour son annuité théorique. */
	public function testAmortizableBaseAtHonorsUnbookedPriorYear(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		$priorStart = date('Y-m-d', strtotime($eFinancialYear['startDate'].' - 2 YEAR'));

		// Mise en service deux ans avant l'exercice courant, aucune dotation enregistrée : le plan
		// théorique porte deux annuités de 300 avant l'exercice de la révision.
		$eAsset = new Asset([
			'accountLabel' => '21540000', 'accountNumber' => '215',
			'value' => 1200.0, 'residualValue' => 0.0,
			'economicMode' => Asset::LINEAR, 'economicDuration' => 48, 'economicDurationScale' => 'month',
			'fiscalMode' => Asset::LINEAR, 'fiscalDuration' => 48, 'fiscalDurationScale' => 'month',
			'acquisitionDate' => $priorStart, 'startDate' => $priorStart,
			'resumeDate' => NULL, 'endedDate' => NULL, 'isExcess' => FALSE,
			'cAmortization' => new \Collection(), 'cRevision' => new \Collection(),
		]);

		$this->assertEquals(600.0, RevisionLib::getAmortizableBaseAt($eAsset, $eFinancialYear), 'les annuités théoriques des exercices passés sont déduites');

	}

	/**
	 * Le dégressif exige trois ans, à la révision comme à la création. La fiche est posée sur
	 * l'élément par getCreateElement avant le build : le callback y lit le mode.
	 */
	public function testDegressiveRevisionKeepsTheThreeYearFloor(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYear;

		$eAssetDegressive = new Asset(['economicMode' => Asset::DEGRESSIVE]);
		$eAssetLinear = new Asset(['economicMode' => Asset::LINEAR]);

		foreach([
			[$eAssetDegressive, 24, ['Revision::durationNew.degressive'], 'refusé sous trois ans en dégressif'],
			[$eAssetDegressive, 36, [], 'accepté à trois ans en dégressif'],
			[$eAssetLinear, 24, [], 'le linéaire garde son plancher à un mois'],
		] as [$eAsset, $duration, $expected, $label]) {

			$eRevision = new Revision(['asset' => $eAsset]);

			$fw = new \FailWatch();
			$eRevision->build(['durationNew'], ['durationNew' => $duration]);

			$this->assertEquals($expected, $this->getCodes($fw), $label);

		}

	}

	/**
	 * Le contrat des deux accesseurs : ils rendent toujours une Revision, vide ou existante, jamais
	 * NULL — un Element ne se compare pas à NULL.
	 *
	 * Et surtout le repli : un exercice qui ne porte qu'un changement de durée n'a pas de
	 * dépréciation, la base doit donc venir de ce changement. Rendre un élément vide dans ce cas
	 * ferait sauter tout le segment, et la révision n'aurait aucun effet sur le plan — c'est arrivé,
	 * pour 9 assertions de ce fichier qui ne disaient pas laquelle des deux règles était en cause.
	 */
	public function testAccessorsAlwaysReturnARevision(): void {

		$cEmpty = new \Collection();

		$this->assertEquals(TRUE, RevisionLib::getForBase($cEmpty)->empty(), 'sans révision, la base rend une Revision vide');
		$this->assertEquals(TRUE, RevisionLib::getForDuration($cEmpty)->empty(), 'et la durée aussi');

		$cDuration = $this->cRevision(36);

		$this->assertEquals(TRUE, RevisionLib::getForBase($cDuration)->notEmpty(), 'un changement de durée seul fournit la base');
		$this->assertEquals(600.0, (float)RevisionLib::getForBase($cDuration)['amortizableBase'], 'celle qu\'il a figée');
		$this->assertEquals(36, (int)RevisionLib::getForDuration($cDuration)['durationNew'], 'et la durée');

		$cDepreciation = $this->cRevision(36, Revision::DEPRECIATION);

		$this->assertEquals(TRUE, RevisionLib::getForDuration($cDepreciation)->notEmpty(), 'une dépréciation seule fournit la durée par défaut');

	}

	/**
	 * Un exercice clos ne se révise pas : la révision réécrirait la durée de la fiche et un plan que sa clôture a doté
	 * (PCG 122-5). L'écran s'ouvre pourtant sur un exercice clos, choisi par le sélecteur d'exercice, d'où le refus de la
	 * page et le geste retiré du menu de la fiche. L'exercice ouvert est le témoin.
	 */
	public function testClosedFinancialYearRefusesTheRevision(): void {

		if($this->requireUser() === FALSE) {
			return;
		}

		$eFinancialYearOpen = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		$eFinancialYearClosed = \financialYear\FinancialYearLib::getAll()->find(fn($e) => $e->isClosed(), limit: 1, default: new \financialYear\FinancialYear());

		if($this->assertDecorPresent($eFinancialYearClosed->notEmpty(), 'un exercice clos') === FALSE) {
			return;
		}

		$eAsset = $this->createLinearAsset();

		$input = [
			'structure' => $this->eStructure['id'],
			'asset' => $eAsset['id'],
			'durationNew' => 72,
			'reason' => 'test',
		];

		foreach(['create' => 'GET', 'doCreate' => 'POST'] as $page => $method) {

			$thrown = $this->replayPage('asset/revision', $page, $method, $this->getUser(), $input, address: ['financialYear' => $eFinancialYearClosed['id']]);

			$this->assertTrue(
				$thrown instanceof \NotExpectedAction and str_contains((string)$this->getRefusedText($thrown), 'acceptCreate'),
				$page.' : l\'exercice clos refuse la révision ('.$this->describeThrown($thrown).')'
			);

		}

		$this->assertEquals(0, Revision::model()->whereAsset($eAsset)->count(), 'aucune révision n\'est écrite');
		$this->assertEquals(48, (int)AssetLib::getById($eAsset['id'])['economicDuration'], 'et la durée de la fiche ne bouge pas');

		foreach([[$eFinancialYearClosed, FALSE], [$eFinancialYearOpen, TRUE]] as [$eFinancialYear, $canRevise]) {

			$thrown = $this->replayPage('asset/index', '/immobilisation/{id}', 'GET', $this->getUser(), [
				'structure' => $this->eStructure['id'],
				'id' => $eAsset['id'],
			], address: ['financialYear' => $eFinancialYear['id']]);

			$this->assertTrue($thrown instanceof \ViewAction, 'la fiche s\'ouvre : '.$this->describeThrown($thrown));
			$this->assertEquals($canRevise, $this->getElementReplayed()['canRevise'], 'le menu de la fiche, exercice '.$eFinancialYear['status']);

		}

	}

	/**
	 * La page juge l'exercice et la fiche avant la transaction. Une clôture ou une vente validée entre-temps se rejoue ici
	 * par un élément périmé : l'exercice clos lu ouvert, puis la fiche vendue lue à l'actif.
	 */
	public function testRevisionIsJudgedAgainUnderLock(): void {

		if($this->requireUser() === FALSE) {
			return;
		}

		\user\ConnectionLib::setOnline($this->getUser());

		$eFinancialYearOpen = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		$eFinancialYearClosed = \financialYear\FinancialYearLib::getAll()->find(fn($e) => $e->isClosed(), limit: 1, default: new \financialYear\FinancialYear());

		if($this->assertDecorPresent($eFinancialYearClosed->notEmpty(), 'un exercice clos') === FALSE) {
			return;
		}

		$eAsset = $this->createLinearAsset();

		$getRefusal = function(\financialYear\FinancialYear $eFinancialYear, Asset $eAsset): ?string {

			try {
				RevisionLib::create(new Revision([
					'asset' => $eAsset,
					'type' => Revision::DURATION,
					'date' => $eFinancialYear['startDate'],
					'financialYear' => $eFinancialYear,
					'amortizableBase' => 500.0,
					'durationOld' => 48,
					'durationNew' => 72,
				]));
			} catch(\FailAction $e) {
				return new \ReflectionProperty(\FailAction::class, 'fail')->getValue($e);
			}

			return NULL;

		};

		$eFinancialYearRead = clone $eFinancialYearClosed;
		$eFinancialYearRead['status'] = \financialYear\FinancialYear::OPEN;

		$this->assertEquals('asset\\Revision::date.inconsistent', $getRefusal($eFinancialYearRead, AssetLib::getById($eAsset['id'])), 'exercice clos entre-temps');

		$eAssetRead = AssetLib::getById($eAsset['id']);
		Asset::model()->update($eAsset, ['status' => Asset::SOLD]);

		$this->assertEquals('asset\\Asset::update.frozen', $getRefusal($eFinancialYearOpen, $eAssetRead), 'fiche vendue entre-temps');
		$this->assertEquals(0, Revision::model()->whereAsset($eAsset)->count(), 'aucune révision n\'est écrite');
		$this->assertEquals(48, (int)AssetLib::getById($eAsset['id'])['economicDuration'], 'et la durée ne bouge pas');

		Asset::model()->update($eAsset, ['status' => Asset::ONGOING]);

		$this->assertEquals(NULL, $getRefusal($eFinancialYearOpen, AssetLib::getById($eAsset['id'])), 'sans rien entre-temps, le changement passe');

	}

	/** Une dépréciation ouvre aussi un segment par une révision, que le refus d'un exercice clos ne ferme pas. */
	public function testDepreciationStillOpensItsSegment(): void {

		if($this->requireUser() === FALSE) {
			return;
		}

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		$eAsset = $this->createLinearAsset();

		$thrown = $this->replayPage('asset/depreciation', 'doCreate', 'POST', $this->getUser(), [
			'structure' => $this->eStructure['id'],
			'asset' => $eAsset['id'],
			'amount' => '50',
			'type' => Depreciation::NORMAL,
			'nonDeductible' => '0',
			'reason' => 'test',
		], address: ['financialYear' => $eFinancialYear['id']]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'la dépréciation est acceptée : '.$this->describeThrown($thrown));
		$this->assertEquals([Revision::DEPRECIATION], Revision::model()->select('type')->whereAsset($eAsset)->getCollection()->getColumn('type'), 'avec sa révision');

	}

}
?>
