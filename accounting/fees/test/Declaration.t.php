<?php
namespace fees;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Le brouillon, le dépôt et la réouverture de la déclaration des honoraires (`DeclarationLib`). En brouillon, les tables
 * ne gardent que les choix de la structure ; le dépôt écrit la seule photo de ce qui est déposé, que la réouverture
 * garde.
 *
 * Le décor pose son propre exercice, en 2031, où la structure F1 n'en a aucun.
 *
 * Lancement : dev/test package=fees file=Declaration
 */
class DeclarationTest extends \account\AccountingTest {

	use \main\PhoneFixture;

	const int YEAR = 2031;

	// Un SIREN fictif, qui passe la clé de contrôle (`\structure\Structure::checkSiren()`)
	const string SIREN = '000000018';

	/** Une somme versée ne se déclare pas en négatif, le schéma n'ayant pas de borne basse. */
	public function testNegativeAmountRefused(): void {

		foreach(['-0.01' => TRUE, '0' => FALSE, '1500.50' => FALSE, '' => FALSE] as $amountDeclared => $isRefused) {

			$fw = new \FailWatch();

			new Amount()->build(['computedGroup', 'nature', 'amountDeclared'], [
				'computedGroup' => Amount::H,
				'nature' => Amount::H,
				'amountDeclared' => (string)$amountDeclared,
			]);

			$this->assertEquals($isRefused, $fw->has('Amount::amountDeclared.negative'), 'montant « '.$amountDeclared.' », lu : '.json_encode($fw->get()));

		}

	}

	public function testDraftKeepsNoAmount(): void {

		$eThirdParty = $this->createBeneficiary('Avocat', 3000.00);

		DeclarationLib::updateDsn(self::YEAR, $eThirdParty, TRUE);

		$eDeclaration = DeclarationLib::getByYear(self::YEAR);

		$this->assertEquals(Declaration::DRAFT, $eDeclaration['status'], 'la déclaration naît au premier choix, en brouillon');
		$this->assertEquals(0, Amount::model()->count(), 'aucun montant gardé en brouillon sans choix de nature');
		$this->assertEquals(3000.00, BeneficiaryLib::getByYear(self::YEAR)['beneficiaries'][$eThirdParty['id']]['total'], 'le calcul fait foi');
		$this->assertTrue(BeneficiaryLib::getByYear(self::YEAR)['beneficiaries'][$eThirdParty['id']]['dsn'], 'le choix se lit avec le calcul');

	}

	public function testDeclareWritesTheSnapshot(): void {

		$eThirdParty = $this->createBeneficiary('Avocat', 3000.00, [
			'type' => \thirdParty\ThirdParty::NATURAL,
			'lastName' => 'DE LA FONTAINE-SAINT-MARTIN DU GARD',
			'firstNames' => 'Jean-Baptiste Marie Joseph',
			'legalCity' => 'SAINT-AMANT-TALLENDE-SUR-ALLIER',
		]);

		DeclarationLib::declare(self::YEAR);

		$eDeclaration = DeclarationLib::getByYear(self::YEAR);
		$snapshot = DeclarationLib::getSnapshot($eDeclaration);

		$this->assertEquals(Declaration::DECLARED, $eDeclaration['status'], 'déclarée');
		$this->assertEquals(FeesSetting::SNAPSHOT_VERSION, $snapshot['version'], 'la photo porte sa version');
		$this->assertEquals('DE LA FONTAINE-SAINT-MARTIN DU', $snapshot['beneficiaries'][0]['lastName'], 'le nom coupé à 30');
		$this->assertEquals('Jean-Baptiste Marie ', $snapshot['beneficiaries'][0]['firstNames'], 'les prénoms coupés à 20');
		$this->assertEquals('SAINT-AMANT-TALLENDE-SUR-A', $snapshot['beneficiaries'][0]['city'], 'la commune coupée à 26');
		$this->assertEquals([Amount::H => ['computed' => 3000.00, 'declared' => 3000.00]], $snapshot['beneficiaries'][0]['amounts'], 'le montant calculé et le montant déposé');

		// La fiche change après le dépôt : la photo ne bouge pas
		$eThirdParty['lastName'] = 'MARTIN';
		\thirdParty\ThirdPartyLib::update($eThirdParty, ['lastName']);

		$this->assertEquals('DE LA FONTAINE-SAINT-MARTIN DU', DeclarationLib::getSnapshot(DeclarationLib::getByYear(self::YEAR))['beneficiaries'][0]['lastName'], 'le relevé déposé se lit dans la photo');

	}

	/**
	 * La raison sociale déclarée est l'exacte, avant la coupe à 50 : l'identifiant que la réception d'une facture ajoute au
	 * tiers d'un homonyme n'en fait pas partie, et une parenthèse qui est à elle reste.
	 */
	public function testHomonymsAreDeclaredUnderTheirExactLegalName(): void {

		$legalNameLong = str_pad('Cabinet long '.uniqid(), 45, 'a');
		$legalName = 'Cabinet '.uniqid();
		$name = 'Cabinet nom '.uniqid();

		$expected = [];

		foreach([
			[$legalName, '100000001', $legalName],
			[$legalName.' (100000002)', '100000002', $legalName],
			[$legalNameLong.' (100000003)', '100000003', $legalNameLong],
			[$legalName.' (Ain)', '100000004', $legalName.' (Ain)'],
			[$legalName.' (100000008)', '100000005', $legalName.' (100000008)'],
			[NULL, '100000006', NULL],
		] as [$legalNameStored, $siren, $legalNameDeclared]) {

			$eThirdParty = $this->createBeneficiary('Avocat', 3000.00, ['legalName' => $legalNameStored, 'siren' => $siren, 'siret' => $siren.'00011']);

			if($legalNameStored === NULL) {

				// Sans build() : la réception écrit ce nom depuis la facture
				$eThirdParty['name'] = $name.\thirdParty\ThirdParty::getNameSuffix($siren);
				\thirdParty\ThirdPartyLib::update($eThirdParty, ['name']);

			}

			$expected[$siren.'00011'] = $legalNameDeclared ?? $name;

		}

		$retained = array_filter(BeneficiaryLib::getByYear(self::YEAR)['beneficiaries'], fn(array $beneficiary) => $beneficiary['isRetained']);
		$rows = array_map(new FeesUi()->getBeneficiaryHead(...), array_values($retained));

		$this->assertEquals(6, count($rows), 'les six bénéficiaires sont au relevé');
		$this->assertTrue(str_contains(end($rows), $name.' ') === FALSE and str_contains(end($rows), $name), 'le relevé donne le nom sans l\'identifiant');
		$this->assertTrue(str_contains(end($rows), 'SIREN 100000006'), 'l\'identifiant y est à part');
		$this->assertFalse(str_contains($rows[0], 'SIREN'), 'et seulement pour le tiers d\'un homonyme');

		DeclarationLib::declare(self::YEAR);

		$eDeclaration = DeclarationLib::getByYear(self::YEAR);
		$snapshot = DeclarationLib::getSnapshot($eDeclaration);

		$declared = array_column($snapshot['beneficiaries'], 'legalName', 'siret');
		ksort($declared);

		$this->assertEquals($expected, $declared, 'chacun est déclaré sous sa raison sociale exacte, avec son SIRET');

		$html = new FeesUi()->getDeclared($this->eStructure, self::YEAR, $eDeclaration, $snapshot, new History());

		foreach(['100000001' => TRUE, '100000002' => TRUE, '100000003' => FALSE] as $siren => $hasSiret) {
			$this->assertEquals($hasSiret, str_contains($html, 'SIRET '.$siren.'00011'), 'au relevé déposé, le SIRET de '.$siren.' distingue deux raisons sociales égales, et elles seules');
		}

		// Le relevé déposé se lit dans sa photo : une raison sociale changée ensuite, identifiant compris, n'y entre pas
		$eThirdParty['legalName'] = $name.' SARL'.\thirdParty\ThirdParty::getNameSuffix('100000006');
		\thirdParty\ThirdPartyLib::update($eThirdParty, ['legalName']);

		$this->assertEquals($snapshot, DeclarationLib::getSnapshot(DeclarationLib::getByYear(self::YEAR)), 'le relevé déposé ne change pas');

	}

	/**
	 * Sous le nom exact, l'identifiant qui le distingue : le numéro de TVA d'un étranger, et le SIREN du SIRET quand celui de
	 * la fiche est mal formé. Au relevé déposé, un étranger sans SIRET se distingue par sa commune.
	 */
	public function testHomonymIdentifierIsShownUnderTheExactName(): void {

		$legalName = 'Atelier '.uniqid();
		$expected = [];

		foreach([
			'BE0100000001' => [['vatNumber' => 'BE 0100.000.001', 'legalCity' => 'Gand'], 'Numéro de TVA BE0100000001', 'GAND'],
			'BE0100000002' => [['vatNumber' => 'BE0100000002', 'legalCity' => 'Anvers'], 'Numéro de TVA BE0100000002', 'ANVERS'],
			'100000003' => [['siren' => '100 000', 'siret' => '10000000300011', 'legalCity' => 'Lens'], 'SIREN 100000003', 'SIRET 10000000300011'],
		] as $identifier => [$properties, $annotation, $annotationDeclared]) {

			$identifier = (string)$identifier;
			$suffix = \thirdParty\ThirdParty::getNameSuffix($identifier);

			$eThirdParty = $this->createBeneficiary('Avocat', 3000.00, $properties + ['legalName' => $legalName.$suffix]);
			$name = 'Atelier nom '.uniqid();

			// Sans build() : la réception écrit ce nom depuis la facture
			$eThirdParty['name'] = $name.$suffix;
			\thirdParty\ThirdPartyLib::update($eThirdParty, ['name']);

			$expected[$eThirdParty['id']] = [$name, $annotation, $annotationDeclared];

		}

		$beneficiaries = BeneficiaryLib::getByYear(self::YEAR)['beneficiaries'];

		foreach($expected as $thirdParty => [$name, $annotation]) {

			$text = $this->getText(new FeesUi()->getBeneficiaryHead($beneficiaries[$thirdParty]));

			$this->assertTrue(str_contains($text, $name.' '.$annotation.' '), $annotation.', sous le nom : '.$text);

		}

		DeclarationLib::declare(self::YEAR);

		$eDeclaration = DeclarationLib::getByYear(self::YEAR);
		$text = $this->getText(new FeesUi()->getDeclared($this->eStructure, self::YEAR, $eDeclaration, DeclarationLib::getSnapshot($eDeclaration), new History()));

		foreach($expected as [, , $annotationDeclared]) {
			$this->assertTrue(str_contains(mb_strtoupper($text), mb_strtoupper($legalName).' '.$annotationDeclared.' '), 'au relevé déposé, '.$annotationDeclared.' : '.$text);
		}

	}

	/** Le texte lu à l'écran, les blocs séparés par une espace. */
	private function getText(string $html): string {
		return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)))));
	}

	public function testDeclareRefusedWithoutNature(): void {

		$eThirdParty = $this->createBeneficiary('Administrateur', 3000.00, account: '65300000');

		$fw = new \FailWatch();

		DeclarationLib::declare(self::YEAR);

		$this->assertTrue($fw->has('Declaration::nature.missing'), 'un 653 sans nature refuse le dépôt');
		$this->assertEquals(Declaration::DRAFT, DeclarationLib::getByYear(self::YEAR)['status'], 'la déclaration reste en brouillon');

		$fw = new \FailWatch();

		DeclarationLib::updateAmount(self::YEAR, $eThirdParty, new Amount(['computedGroup' => Amount::UNPROPOSED, 'nature' => Amount::JP]), 'nature');
		DeclarationLib::declare(self::YEAR);

		$this->assertTrue($fw->ok(), 'la nature choisie, le dépôt passe');
		$this->assertEquals([Amount::JP => ['computed' => 3000.00, 'declared' => 3000.00]], DeclarationLib::getSnapshot(DeclarationLib::getByYear(self::YEAR))['beneficiaries'][0]['amounts'], 'déposé en jetons de présence');

	}

	public function testOneAmountByComputedGroup(): void {

		$eThirdParty = $this->createBeneficiary('Administrateur', 3000.00, account: '65300000');

		DeclarationLib::updateAmount(self::YEAR, $eThirdParty, new Amount(['computedGroup' => Amount::UNPROPOSED, 'nature' => Amount::JP]), 'nature');

		$eBeneficiary = Beneficiary::model()->select(['id'])->get();

		try {
			// Hors AmountLib et hors build() : c'est la clé unique de la table que le cas éprouve
			$eAmount = new Amount(['beneficiary' => $eBeneficiary, 'computedGroup' => Amount::UNPROPOSED, 'nature' => Amount::AR, 'amountDeclared' => NULL]);
			Amount::model()->insert($eAmount);
			$this->assertTrue(FALSE, 'une seconde ligne du même groupe est refusée par la clé');
		} catch(\DuplicateException) {
			$this->assertTrue(TRUE, 'une seconde ligne du même groupe est refusée par la clé');
		}

		DeclarationLib::updateAmount(self::YEAR, $eThirdParty, new Amount(['computedGroup' => Amount::UNPROPOSED, 'nature' => Amount::AR]), 'nature');
		DeclarationLib::updateAmount(self::YEAR, $eThirdParty, new Amount(['computedGroup' => Amount::UNPROPOSED, 'amountDeclared' => 2500.00]), 'amountDeclared');

		$this->assertEquals([[Amount::AR, 2500.00]], Amount::model()->select(['nature', 'amountDeclared'])->getCollection()->makeArray(fn(Amount $eAmount) => [$eAmount['nature'], $eAmount['amountDeclared']]), 'le choix se remplace, une propriété à la fois');

		DeclarationLib::updateAmount(self::YEAR, $eThirdParty, new Amount(['computedGroup' => Amount::UNPROPOSED, 'nature' => Amount::JP]), 'nature');

		$this->assertEquals([[Amount::JP, 2500.00]], Amount::model()->select(['nature', 'amountDeclared'])->getCollection()->makeArray(fn(Amount $eAmount) => [$eAmount['nature'], $eAmount['amountDeclared']]), 'changer la nature garde le montant déclaré');

	}

	/** Un autre montant déposé garde le montant calculé à côté de lui dans la photo, que la vue déposée affiche dessous. */
	public function testSnapshotKeepsTheComputedAmount(): void {

		$eThirdParty = $this->createBeneficiary('Avocat', 3000.00);

		DeclarationLib::updateAmount(self::YEAR, $eThirdParty, new Amount(['computedGroup' => Amount::H, 'amountDeclared' => 2800.00]), 'amountDeclared');
		DeclarationLib::declare(self::YEAR);

		$snapshot = DeclarationLib::getSnapshot(DeclarationLib::getByYear(self::YEAR));

		$this->assertEquals([Amount::H => ['computed' => 3000.00, 'declared' => 2800.00]], $snapshot['beneficiaries'][0]['amounts'], 'le montant déposé et le montant calculé, chacun le sien');

	}

	/** Un autre montant sur un compte qui propose sa nature la prend ; sur un compte qui n'en propose pas, il attend qu'elle soit choisie. */
	public function testAmountDeclaredWithoutChoice(): void {

		$eThirdPartyLawyer = $this->createBeneficiary('Avocat', 3000.00);

		DeclarationLib::updateAmount(self::YEAR, $eThirdPartyLawyer, new Amount(['computedGroup' => Amount::H, 'amountDeclared' => 2800.00]), 'amountDeclared');

		$this->assertEquals([[Amount::H, 2800.00]], Amount::model()->select(['nature', 'amountDeclared'])->getCollection()->makeArray(fn(Amount $eAmount) => [$eAmount['nature'], $eAmount['amountDeclared']]), 'le 6226 prend la nature Honoraires');

		$eThirdPartyAdministrator = $this->createBeneficiary('Administrateur', 3000.00, account: '65300000');

		$fw = new \FailWatch();

		DeclarationLib::updateAmount(self::YEAR, $eThirdPartyAdministrator, new Amount(['computedGroup' => Amount::UNPROPOSED, 'amountDeclared' => 2800.00]), 'amountDeclared');

		$this->assertTrue($fw->has('Amount::nature.missing'), 'un 653 sans nature refuse un autre montant');
		$this->assertFalse(Beneficiary::model()->whereThirdParty($eThirdPartyAdministrator)->exists(), 'le refus n\'écrit pas le bénéficiaire');
		$this->assertEquals(1, Amount::model()->count(), 'ni son montant');

	}

	/** L'année se lit de la première que le schéma connaît jusqu'à l'année en cours, et s'ouvre sur l'année civile d'avant. */
	public function testYears(): void {

		$this->setClock('2027-03-15 10:00:00');

		$this->assertEquals([2025, 2026, 2027], DeclarationLib::getYears(), 'de 2025 à l\'année en cours');
		$this->assertEquals(2026, DeclarationLib::getDefaultYear(), 'l\'année qui se déclare');

		$this->setClock('2025-06-01 10:00:00');

		$this->assertEquals(2025, DeclarationLib::getDefaultYear(), 'jamais avant la première année couverte');

	}

	public function testChoiceOfABeneficiaryOutOfTheReport(): void {

		$eThirdPartyRetained = $this->createBeneficiary('Avocat', 3000.00);
		$eThirdPartyBelow = $this->createBeneficiary('Notaire', 1000.00);

		DeclarationLib::updateDsn(self::YEAR, $eThirdPartyBelow, TRUE);

		$this->assertTrue(Beneficiary::model()->whereThirdParty($eThirdPartyBelow)->exists(), 'en brouillon, le choix d\'un tiers sous le seuil reste en base');

		DeclarationLib::declare(self::YEAR);

		$this->assertFalse(Beneficiary::model()->whereThirdParty($eThirdPartyBelow)->exists(), 'le dépôt efface le choix d\'un tiers sorti du relevé');
		$this->assertEquals([$eThirdPartyRetained['id']], array_column(DeclarationLib::getSnapshot(DeclarationLib::getByYear(self::YEAR))['beneficiaries'], 'thirdParty'), 'seul le bénéficiaire retenu est déposé');

	}

	public function testReopenKeepsTheSnapshot(): void {

		$eThirdParty = $this->createBeneficiary('Avocat', 3000.00);

		$fw = new \FailWatch();

		DeclarationLib::reopen(self::YEAR);

		$this->assertTrue($fw->has('Declaration::status.draft'), 'une déclaration qui n\'existe pas encore ne se rouvre pas');

		DeclarationLib::updateDsn(self::YEAR, $eThirdParty, FALSE);

		$fw = new \FailWatch();

		DeclarationLib::reopen(self::YEAR);

		$this->assertTrue($fw->has('Declaration::status.draft'), 'un brouillon ne se rouvre pas');

		DeclarationLib::declare(self::YEAR);

		$fw = new \FailWatch();

		DeclarationLib::declare(self::YEAR);
		DeclarationLib::updateDsn(self::YEAR, $eThirdParty, TRUE);

		$this->assertEquals(['Declaration::status.declared', 'Declaration::status.declared'], array_column($fw->get(), 1), 'une déclaration déposée ne se redépose ni ne change');
		$this->assertFalse(BeneficiaryLib::getByYear(self::YEAR)['beneficiaries'][$eThirdParty['id']]['dsn'], 'le choix refusé n\'est pas écrit');

		$fw = new \FailWatch();

		DeclarationLib::reopen(self::YEAR);

		$eDeclaration = DeclarationLib::getByYear(self::YEAR);

		$this->assertTrue($fw->ok(), 'une déclaration déposée se rouvre');
		$this->assertEquals(Declaration::DRAFT, $eDeclaration['status'], 'le calcul refait foi');
		$this->assertEquals(3000.00, DeclarationLib::getSnapshot($eDeclaration)['beneficiaries'][0]['amounts'][Amount::H]['declared'], 'la photo du dépôt reste');
		$this->assertEquals([History::DECLARE, History::REOPEN], History::model()->select(['action'])->sort(['id' => SORT_ASC])->getColumn('action'), 'l\'historique porte les deux gestes');

	}

	/**
	 * Une fiche que l'annuaire n'a pas su compléter est écartée 24 h, mais pas une fiche que la fin du temps de la
	 * requête web a coupée : geo.api.gouv.fr s'arrête avec l'annuaire, et la fiche reste au geste suivant. Chaque
	 * appel reçoit ici une réponse lue, pour que seule la fin du temps décide.
	 */
	public function testDirectoryTimeCutDoesNotSetAside(): void {

		$eThirdParty = $this->createBeneficiary('Avocat', 3000.00, ['siren' => self::SIREN, 'legalPostcode' => '63450', 'legalCity' => 'Tallende']);
		$key = DeclarationLib::getDirectoryFailedKey($eThirdParty);

		$asked = 0;
		$isOpen = TRUE;

		\thirdParty\ThirdPartyLib::$directoryOpen = function() use(&$isOpen): bool {
			return $isOpen;
		};

		$directory = fn(array $params): ?string => json_encode(['results' => []]);

		try {

			// Le temps se termine pendant l'appel à geo.api.gouv.fr
			$place = function(array $arguments) use(&$asked, &$isOpen): ?array {
				$asked++;
				$isOpen = FALSE;
				return [];
			};

			$this->assertEquals(0, DeclarationLib::completeFromDirectory(self::YEAR, $directory, $place), 'rien de complété');
			$this->assertEquals(1, $asked, 'la commune a été demandée');
			$this->assertFalse(\Cache::redis()->get($key), 'coupée par le temps, la fiche n\'est pas écartée');

			// Le temps est déjà passé : aucune fiche n'est demandée
			DeclarationLib::completeFromDirectory(self::YEAR, $directory, $place);

			$this->assertEquals(1, $asked, 'aucun appel après la fin du temps');
			$this->assertFalse(\Cache::redis()->get($key), 'toujours pas écartée');

			// L'annuaire et geo.api.gouv.fr répondent, sans rien donner : la fiche est écartée
			$isOpen = TRUE;

			DeclarationLib::completeFromDirectory(self::YEAR, $directory, fn(array $arguments): ?array => []);

			$this->assertTrue(\Cache::redis()->get($key) !== FALSE, 'l\'annuaire a répondu sans rien donner, la fiche est écartée');

		} finally {
			\thirdParty\ThirdPartyLib::$directoryOpen = NULL;
			\Cache::redis()->delete($key);
		}

	}

	/**
	 * Un annuaire qui ne répond pas n'a rien dit de la fiche : elle reste au geste suivant, que geo.api.gouv.fr ait
	 * échoué lui aussi ou rendu une liste vide. Le temps de la requête web court encore pendant tout le cas.
	 */
	public function testDirectoryFailureDoesNotSetAside(): void {

		$eThirdParty = $this->createBeneficiary('Avocat', 3000.00, ['siren' => self::SIREN, 'legalPostcode' => '63450', 'legalCity' => 'Tallende']);
		$key = DeclarationLib::getDirectoryFailedKey($eThirdParty);

		$asked = 0;

		\thirdParty\ThirdPartyLib::$directoryOpen = fn(): bool => TRUE;

		$directory = function(array $params) use(&$asked): ?string {
			$asked++;
			return NULL;
		};

		try {

			$this->assertEquals(0, DeclarationLib::completeFromDirectory(self::YEAR, $directory, fn(array $arguments): ?array => NULL), 'rien de complété');
			$this->assertTrue($asked > 0, 'l\'annuaire a été demandé');
			$this->assertFalse(\Cache::redis()->get($key), 'l\'annuaire et geo.api.gouv.fr sans réponse, la fiche n\'est pas écartée');

			DeclarationLib::completeFromDirectory(self::YEAR, $directory, fn(array $arguments): ?array => []);

			$this->assertFalse(\Cache::redis()->get($key), 'l\'annuaire sans réponse, la fiche n\'est pas écartée même quand geo.api.gouv.fr répond');

			DeclarationLib::completeFromDirectory(self::YEAR, fn(array $params): ?string => '<html>quota</html>', fn(array $arguments): ?array => []);

			$this->assertFalse(\Cache::redis()->get($key), 'une page qui n\'est pas une liste de résultats ne vaut pas une réponse');

		} finally {
			\thirdParty\ThirdPartyLib::$directoryOpen = NULL;
			\Cache::redis()->delete($key);
		}

	}

	/**
	 * Au téléphone, « Montant TTC (€) » se lit une fois en tête du relevé, du Contrôle et du relevé déposé, et chaque rang
	 * garde son montant. Bug nommé : un intitulé perdu avec les libellés des rangs, ou un geste du Contrôle resté caché.
	 */
	public function testTheAmountIsNamedOnceOnThePhone(): void {

		$this->createBeneficiary('Avocat', 3000.00);
		$this->createBeneficiary('Notaire', 1200.00);
		$this->createBeneficiary('Géomètre', 300.00);
		$this->createBeneficiary('Administrateur', 2500.00, account: '65300000');

		$report = BeneficiaryLib::getByYear(self::YEAR);
		$ui = new FeesUi();

		$eStructure = new class($this->eStructure->getArrayCopy()) extends \structure\Structure {

			// Les gestes du Contrôle suivent ce droit, qui lit le compte en ligne : il n'est pas ce que le cas éprouve
			public function canManageAccounting(): bool {
				return TRUE;
			}

		};

		$beneficiaries = $this->getPhoneDocument($ui->getBeneficiaries($this->eStructure, self::YEAR, $report));
		$check = $this->getPhoneDocument($ui->getCheck($eStructure, self::YEAR, DeclarationLib::getByYear(self::YEAR), $report, [], [], new \Collection()));

		$this->assertEquals(['Bénéficiaire', 'Montant TTC (€)'], $this->getPhoneHead($beneficiaries), 'le relevé');
		$this->assertEquals(['Écriture ou bénéficiaire', 'Montant TTC (€)'], $this->getPhoneHead($check), 'le Contrôle');

		foreach(['Avocat' => '3 000,00', 'Notaire' => '1 200,00', 'Administrateur' => '2 500,00', 'Géomètre' => '300,00'] as $name => $amount) {
			$this->assertEquals($amount, $this->getRowAmount($beneficiaries, $name), $name.', au relevé');
		}

		$this->assertTrue(in_array('1 écriture', array_map($this->getPhoneText(...), iterator_to_array($this->getRow($beneficiaries, 'Géomètre')?->children ?? [])), TRUE), 'sous le seuil, le rang dit son nombre d\'écritures, qu\'aucun détail ne donne');

		$this->assertEquals('2 500,00', $this->getRowAmount($check, 'Administrateur'), 'au Contrôle');
		$this->assertEquals('Compléter la fiche', $this->getPhoneText($this->getRow($check, 'Administrateur')?->querySelector('td:last-child a[href]')), 'le Contrôle garde le geste qu\'il attend');

		// La photo d'un dépôt n'a que ce que la déclaration porte
		$declared = $this->getPhoneDocument($ui->getDeclared($this->eStructure, self::YEAR, new Declaration(['status' => Declaration::DECLARED]), ['beneficiaries' => [[
			'legalName' => 'Avocat', 'type' => NULL, 'lastName' => NULL, 'firstNames' => NULL, 'siret' => NULL, 'city' => NULL, 'dsn' => FALSE,
			'amounts' => [Amount::H => ['computed' => 3000.00, 'declared' => 2800.00]],
		]]], new History()));

		$this->assertEquals(['Bénéficiaire', 'Montant TTC (€)'], $this->getPhoneHead($declared), 'le relevé déposé');
		$this->assertEquals('2 800,00Montant calculé 3 000,00', $this->getRowAmount($declared, 'Avocat'), 'le montant déposé et le calculé');

		foreach([$beneficiaries, $check, $declared] as $document) {
			$this->assertEquals(0, $document->querySelectorAll('[data-label]')->length, 'aucun rang ne réécrit l\'intitulé');
		}

	}

	/** Le rang dont le sujet commence par ce nom. */
	private function getRow(\Dom\HTMLDocument $document, string $name): ?\Dom\Element {
		return array_find(iterator_to_array($document->querySelectorAll('tbody > tr')), fn(\Dom\Element $row) => str_starts_with($this->getPhoneText($row), $name));
	}

	/** Sa dernière valeur alignée à droite, vide quand le rang ou la valeur manque. */
	private function getRowAmount(\Dom\HTMLDocument $document, string $name): string {
		return strtr($this->getPhoneText($this->getRow($document, $name)?->querySelector('td:nth-last-child(1 of .text-end)')), ["\u{A0}" => ' ', "\u{202F}" => ' ']);
	}

	/**
	 * Un bénéficiaire payé à la date de sa charge, sur un exercice de trésorerie de 2031. Hors des Lib et hors
	 * `build()` : `FinancialYearLib::create()` écrirait au journal de sécurité, et build() refuserait une écriture
	 * d'un exercice qui n'est pas celui du jour ; le relevé ne lit que le compte, le tiers, la date et le montant.
	 */
	private function createBeneficiary(string $name, float $amount, array $properties = [], string $account = '62260000'): \thirdParty\ThirdParty {

		$eFinancialYear = \financialYear\FinancialYear::model()
			->select(\financialYear\FinancialYear::getSelection())
			->whereStartDate(self::YEAR.'-01-01')
			->get();

		if($eFinancialYear->empty()) {

			$eFinancialYear = new \financialYear\FinancialYear([
				'startDate' => self::YEAR.'-01-01',
				'endDate' => self::YEAR.'-12-31',
				'status' => \financialYear\FinancialYear::OPEN,
				'accountingType' => \financialYear\FinancialYear::CASH,
				'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
				'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			] + \financialYear\FinancialYearLib::getLastFinancialYear()->extracts(['taxSystem', 'legalCategory']));

			\financialYear\FinancialYear::model()->insert($eFinancialYear);

		}

		$eThirdParty = new \thirdParty\ThirdParty(['name' => $name.' '.uniqid()] + $properties);

		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$eOperation = new \journal\Operation([
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'financialYear' => $eFinancialYear,
			'accountNumber' => rtrim($account, '0'),
			'accountLabel' => $account,
			'thirdParty' => $eThirdParty,
			'date' => self::YEAR.'-03-01',
			'description' => 'TEST '.$account,
			'amount' => $amount,
			'type' => \journal\Operation::DEBIT,
		]);

		$eOperation['occurredAt'] ??= $eOperation['date'];
		\journal\Operation::model()->insert($eOperation);

		return \thirdParty\ThirdPartyLib::getById($eThirdParty['id']);

	}

}
?>
