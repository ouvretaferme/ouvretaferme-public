<?php
namespace financialYear;

/**
 * Un exercice repris d'un FEC, clos dans Ouvretaferme, puis le FEC de l'exercice suivant : le 101, le 108 et le 12
 * au soir du premier jour sont ceux du cabinet, ou le fichier est refusé avec les comptes et les montants qui
 * diffèrent (ImportLib::getOpeningGaps()).
 *
 * Entreprise individuelle en trésorerie. La clôture de 2021 vire le 108 au 101 (ClosingLib::closeFinancialYear()), et
 * l'ouverture de 2022 affecte le résultat au 108 (OpeningLib::getResultOperation()). Le fichier de 2022 porte le 108
 * et le 12 en à-nouveaux, puis une OD du premier jour qui les vire au 10120000.
 *
 * Les refus et le remplacement se jouent par les deux entrées : le lot de l'écran (buildLot(), importLot(),
 * treatImport()) et la reprise en ligne de commande (RepriseLib::import()). Seul le fichier déposé est écrit à la main : la clôture, l'ouverture et
 * la validation sont celles du produit. Les exercices 2021 et 2022 manquent à la structure de référence.
 *
 * Lancement : dev/test package=financialYear file=RepriseOpeningGap
 */
class RepriseOpeningGapTest extends \account\AccountingTest {

	const HEADER = 'JournalCode|JournalLib|EcritureNum|EcritureDate|CompteNum|CompteLib|CompAuxNum|CompAuxLib|PieceRef|PieceDate|EcritureLib|Debit|Credit|EcritureLet|DateLet|ValidDate|Montantdevise|Idevise';

	/** 2021 : apport de 10 000, retrait de 1 500, résultat de 3 000. Le 108 finit à -8 500, la banque à 11 500. */
	const LINES_2021 = [
		['ODB', 'OD Bilan', '1', '20210101', '51200000', 10000.0, 0.0],
		['ODB', 'OD Bilan', '1', '20210101', '10820000', 0.0, 10000.0],
		['OD', 'OD', '2', '20210301', '10810000', 1500.0, 0.0],
		['OD', 'OD', '2', '20210301', '51200000', 0.0, 1500.0],
		['VEN', 'Ventes', '3', '20210601', '51200000', 4000.0, 0.0],
		['VEN', 'Ventes', '3', '20210601', '70110000', 0.0, 4000.0],
		['ACH', 'Achats', '4', '20211231', '60110000', 1000.0, 0.0],
		['ACH', 'Achats', '4', '20211231', '51200000', 0.0, 1000.0],
	];

	const LINES_2022 = [
		['ODB', 'OD Bilan', '1', '20220101', '51200000', 11500.0, 0.0],
		['ODB', 'OD Bilan', '1', '20220101', '10810000', 1500.0, 0.0],
		['ODB', 'OD Bilan', '1', '20220101', '10820000', 0.0, 10000.0],
		['ODB', 'OD Bilan', '1', '20220101', '12000000', 0.0, 3000.0],
		['OD', 'OD', '2', '20220101', '10820000', 10000.0, 0.0],
		['OD', 'OD', '2', '20220101', '10810000', 0.0, 1500.0],
		['OD', 'OD', '2', '20220101', '12000000', 3000.0, 0.0],
		['OD', 'OD', '2', '20220101', '10120000', 0.0, 11500.0],
		['VEN', 'Ventes', '3', '20221231', '51200000', 200.0, 0.0],
		['VEN', 'Ventes', '3', '20221231', '70110000', 0.0, 200.0],
	];

	/** Les soldes du cabinet au soir du 01/01/2022, débit moins crédit, posés à la main depuis LINES_2022. */
	const EXPECTED = ['101' => -11500.0, '108' => 0.0, '12' => 0.0, '445' => 0.0, '512' => 11500.0];

	/** Les 1 500 € de 2021 et ceux de 2022 virés une fois chacun, au 31/12/2022. */
	const EXPECTED_DRAWN = ['101' => -7000.0, '108' => -3000.0, '12' => 0.0, '445' => 0.0, '512' => 10000.0];

	private \user\User $eUser;
	private ?string $path = NULL;
	private array $output = [];

	/** Les virements signalés du dernier fichier déposé. */
	private array $mentions = [];

	/** Les affectations signalées du même fichier. */
	private array $shared = [];

	public function setUp(): void {

		// Un interblocage dans parent::setUp() passe par tearDown(), qui lit la structure connectée
		\structure\Structure::setConnected($this->eStructure);

		parent::setUp();

		if(Import::model()->whereStatus(Import::FEEDBACK_REQUESTED)->count() > 0) {
			throw new \Exception('Un import attend sa réponse sur la structure '.self::STRUCTURE.' : le lot du test ne serait pas le seul');
		}

		$this->eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereId(\structure\Member::model()->select('user')->whereStructure($this->eStructure)->whereStatus(\structure\Member::IN)->getValue('user'))
			->get();

		\user\ConnectionLib::setOnline($this->eUser);

		$this->eStructure = \structure\StructureLib::getById(self::STRUCTURE);
		\structure\Structure::setConnected($this->eStructure);
		\structure\StructureLib::connectDatabase($this->eStructure, migrate: FALSE);

	}

	public function tearDown(): void {

		if($this->path !== NULL and is_file($this->path)) {
			unlink($this->path);
		}

		parent::tearDown();

		\structure\Structure::resetConnected();
		\user\ConnectionLib::setOnline(new \user\User());

	}

	/**
	 * Garder l'ouverture virerait le 108 et le 12 deux fois : refus sur l'écran et en ligne de commande, rien d'écrit,
	 * puis le même fichier passe avec « Remplacer ».
	 */
	public function testSkipRefused(): void {

		$eFinancialYear = $this->createOpened();
		$opening = $this->getBalances($eFinancialYear, '2022-01-01');

		$eImport = $this->deposit(self::LINES_2022, '2022');
		$cImport = ImportLib::getLot();

		$this->assertEquals([Import::REPLACE], $cImport[$eImport['id']]['openingGaps']['actions'], 'seul « Remplacer » est possible');
		$this->assertEquals([
			'10100000' => ['opening' => -8500.0, 'file' => 0.0, 'gap' => 8500.0],
			'10800000' => ['opening' => -3000.0, 'file' => -8500.0, 'gap' => -5500.0],
			'12000000' => ['opening' => 0.0, 'file' => -3000.0, 'gap' => -3000.0],
		], $cImport[$eImport['id']]['openingGaps']['kept'], 'l\'écart compte par compte avec l\'ouverture en place');
		$this->assertEquals([
			'10100000' => ['opening' => -8500.0, 'file' => 0.0, 'gap' => 8500.0],
			'10800000' => ['opening' => 0.0, 'file' => -8500.0, 'gap' => -8500.0],
		], $cImport[$eImport['id']]['openingGaps']['closing'], 'l\'écart avec la clôture, que l\'écran montre');

		$html = $this->getTunnel();

		$this->assertTrue(str_contains($html, '10800000'), 'l\'écran montre les comptes');
		$this->assertFalse(str_contains($html, 'value="'.Import::SKIP.'"'), '« Ne pas les importer » n\'est pas proposé');

		$fw = new \FailWatch();
		ImportLib::buildLot($this->eStructure, $cImport, ['financialYearStatus' => ['2022-01-01' => Import::OPEN], 'openingAction' => ['2022-01-01' => Import::SKIP]]);

		$this->assertTrue($fw->has('Import::openingAction.gap'), 'un « Ne pas les importer » posté est refusé : '.json_encode($fw->get()));
		$this->assertEquals($opening, $this->getBalances($eFinancialYear, '2022-01-01'), 'rien n\'est écrit');

		$this->launch('2022', Import::REPLACE, $eImport);

		$this->assertEquals(self::EXPECTED, $this->getBalances($eFinancialYear, '2022-01-01'), 'le même fichier passe avec « Remplacer »');

	}

	public function testCommandSkipRefused(): void {

		$eFinancialYear = $this->createOpened();
		$opening = $this->getBalances($eFinancialYear, '2022-01-01');

		$message = NULL;

		try {
			$this->command(self::LINES_2022, '2022', Import::SKIP);
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertTrue(str_contains((string)$message, 'seul opening=replace est possible'), 'opening=skip est refusé : '.$message);
		$this->assertTrue(str_contains(implode("\n", $this->output), '10800000 : -3 000,00 en place, -8 500,00 dans le fichier, écart -5 500,00'), 'les comptes et les montants sont imprimés : '.implode(' / ', $this->output));
		$this->assertEquals($opening, $this->getBalances($eFinancialYear, '2022-01-01'), 'rien n\'est écrit');
		$this->assertEquals(0, Import::model()->whereFinancialYear($eFinancialYear)->count(), 'aucun import n\'est créé');

		$this->command(self::LINES_2022, '2022', Import::REPLACE);

		$this->assertEquals(self::EXPECTED, $this->getBalances($eFinancialYear, '2022-01-01'), 'opening=replace reprend les soldes du cabinet');
		$this->assertTrue(str_contains(implode("\n", $this->output), 'dans les capitaux propres'), 'l\'écart accepté est imprimé');

	}

	/** Une ouverture validée ne se retire plus : le fichier est refusé au dépôt, avec la raison. */
	public function testValidatedRefused(): void {

		$eFinancialYear = $this->createOpened();

		\journal\OperationLib::lockUntilDate($eFinancialYear, '2022-01-01', NULL);

		$this->assertFalse(ImportLib::isOpeningReplaceable($eFinancialYear), 'l\'ouverture est acquise');

		$problems = $this->read(self::LINES_2022, '2022');

		$this->assertEquals(['content.opening'], array_keys($problems), 'le fichier est refusé');

		$gaps = $problems['content.opening']['items'][0][1];

		$this->assertEquals(['kept', 'validated', []], [$gaps['refusal'], $gaps['keptBy'], $gaps['actions']], 'l\'écran sait pourquoi');
		$this->assertTrue(str_contains(new ImportUi()->getProblems('fichier.txt', $problems), '10800000'), 'le refus nomme les comptes');

		$this->command(self::LINES_2022, '2022', NULL);

		$this->assertTrue(str_contains(implode("\n", $this->output), 'ses écritures sont validées'), 'la ligne de commande donne la raison : '.implode(' / ', $this->output));
		$this->assertEquals(0, Import::model()->whereFinancialYear($eFinancialYear)->count(), 'aucun import n\'est créé');

	}

	/** Une ouverture validée et un fichier qui la reprend sans refaire l'affectation : il passe, à-nouveaux écartés. */
	public function testValidatedWithoutGap(): void {

		$eFinancialYear = $this->createOpened();

		\journal\OperationLib::lockUntilDate($eFinancialYear, '2022-01-01', NULL);

		foreach([FALSE, TRUE] as $isCommand) {

			$lines = [
				['ODB', 'OD Bilan', '1', '20220101', '51200000', 11500.0, 0.0],
				['ODB', 'OD Bilan', '1', '20220101', '10100000', 0.0, 8500.0],
				['ODB', 'OD Bilan', '1', '20220101', '12000000', 0.0, 3000.0],
				['VEN', 'Ventes', $isCommand ? '4' : '3', $isCommand ? '20221230' : '20221231', '51200000', 200.0, 0.0],
				['VEN', 'Ventes', $isCommand ? '4' : '3', $isCommand ? '20221230' : '20221231', '70110000', 0.0, 200.0],
			];

			$eImport = $isCommand ? $this->command($lines, '2022', NULL) : $this->launch('2022', NULL, $this->deposit($lines, '2022'));

			$this->assertEquals([Import::DONE, Import::SKIP], [$eImport['status'], $eImport['openingAction']], 'les à-nouveaux sont écartés '.implode(' / ', $this->output));
			$this->assertEquals(['101' => -8500.0, '108' => -3000.0, '12' => 0.0, '445' => 0.0, '512' => 11500.0], $this->getBalances($eFinancialYear, '2022-01-01'), 'l\'ouverture reste');

		}

	}

	public function testReplaceCommand(): void {

		$eFinancialYear = $this->createOpened();

		$eImport = $this->command(self::LINES_2022, '2022', Import::REPLACE);

		$this->assertEquals(Import::DONE, $eImport['status'], implode(' / ', $this->output));
		$this->assertEquals(self::EXPECTED, $this->getBalances($eFinancialYear, '2022-01-01'), 'soldes du cabinet');

	}

	/**
	 * Le 108 est déjà soldé dans le fichier : les à-nouveaux du cabinet sont ceux de Ouvretaferme, sans aucun écart.
	 * L'OD du cabinet refait l'affectation du résultat : seul « Remplacer » reste.
	 */
	public function testAllocationRepeated(): void {

		$eFinancialYear = $this->createOpened();

		$eImport = $this->deposit([
			['ODB', 'OD Bilan', '1', '20220101', '51200000', 11500.0, 0.0],
			['ODB', 'OD Bilan', '1', '20220101', '10100000', 0.0, 8500.0],
			['ODB', 'OD Bilan', '1', '20220101', '12000000', 0.0, 3000.0],
			['OD', 'OD', '2', '20220101', '12000000', 3000.0, 0.0],
			['OD', 'OD', '2', '20220101', '10100000', 0.0, 3000.0],
		], '2022');

		$gaps = ImportLib::getLot()[$eImport['id']]['openingGaps'];

		$this->assertEquals([Import::REPLACE], $gaps['actions'], 'l\'affectation compte dans l\'écart');
		$this->assertEquals([], $gaps['closing'], 'aucun écart avec la clôture');

		$this->launch('2022', Import::REPLACE, $eImport);

		$this->assertEquals(self::EXPECTED, $this->getBalances($eFinancialYear, '2022-01-01'), 'l\'affectation n\'est écrite qu\'une fois');

	}

	/** Un écart hors des capitaux propres, jusqu'au centime : ni « Remplacer » ni « Ne pas les importer ». */
	public function testOutsideEquityRefused(): void {

		$this->createOpened();

		foreach([10.0, 0.01] as $gap) {

			$lines = self::LINES_2022;
			$lines[0][5] += $gap;
			$lines[2][6] += $gap;

			$problems = $this->read($lines, '2022');

			$this->assertEquals(['content.opening'], array_keys($problems), 'le fichier est refusé à '.$gap);

			$gaps = $problems['content.opening']['items'][0][1];

			$this->assertEquals('closing', $gaps['refusal'], 'l\'écart sort des capitaux propres');
			$this->assertEquals(['opening' => 11500.0, 'file' => round(11500 + $gap, 2), 'gap' => $gap], $gaps['closing'][51200000], 'la banque et son montant');

		}

		$this->command($lines, '2022', Import::REPLACE);

		$this->assertTrue(str_contains(implode("\n", $this->output), 'refusé : content.opening'), 'la ligne de commande refuse aussi : '.implode(' / ', $this->output));

	}

	/** Une dette fournisseur reclassée en banque garde le total du bilan, pas ses postes. */
	public function testOtherPostRefused(): void {

		$this->createOpened();

		$lines = self::LINES_2022;
		$lines[0][5] = 11600.0;
		$lines[] = ['ODB', 'OD Bilan', '1', '20220101', '40100000', 0.0, 100.0];

		$this->assertEquals(['content.opening'], array_keys($this->read($lines, '2022')), 'deux postes hors des capitaux propres diffèrent');

	}

	/** La banque sous un autre numéro n'est pas un écart. */
	public function testBankRenumbered(): void {

		$this->createOpened();

		$lines = array_map(fn(array $line) => array_replace($line, [4 => ($line[4] === '51200000') ? '51210000' : $line[4]]), self::LINES_2022);

		$eImport = $this->deposit($lines, '2022');
		$gaps = ImportLib::getLot()[$eImport['id']]['openingGaps'];

		$this->assertEquals([Import::REPLACE], $gaps['actions'], 'le fichier peut remplacer');
		$this->assertFalse(array_any(array_keys($gaps['closing']), fn(int|string $account) => str_starts_with((string)$account, '512')), 'la banque n\'est pas un écart');

	}

	/** Sans à-nouveaux, l'affectation du premier jour que l'ouverture a déjà passée est refusée ; le même virement du 108 se signale. */
	public function testWithoutOpeningRepeated(): void {

		$this->createOpened();

		$sale = array_slice(self::LINES_2022, 8);

		$result = [['OD', 'OD', '2', '20220101', '12000000', 3000.0, 0.0], ['OD', 'OD', '2', '20220101', '10120000', 0.0, 3000.0]];
		$owner = [['OD', 'OD', '3', '20220101', '10820000', 8500.0, 0.0], ['OD', 'OD', '3', '20220101', '10120000', 0.0, 8500.0]];

		foreach([[[...$result, ...$sale], 0], [[...$result, ...$owner, ...$sale], 1]] as [$lines, $count]) {

			$problems = $this->read($lines, '2022');

			$this->assertEquals(['content.opening'], array_keys($problems), 'l\'affectation répétée est refusée');

			$gaps = $problems['content.opening']['items'][0][1];
			$html = new ImportUi()->getProblems('fichier.txt', $problems);

			$this->assertEquals(['repeated', [['12000000', 3000.0, '2']], $count], [$gaps['refusal'], array_map(fn(array $line) => [$line['account'], $line['amount'], $line['number']], $gaps['repeated']), count($gaps['owner'])], 'le refus nomme l\'écriture du 12');
			$this->assertEquals([TRUE, $count === 1], [str_contains($html, 'compte 12, le résultat à affecter') and str_contains($html, '12000000'), str_contains($html, '10820000')], 'l\'écran la montre, et le virement du 108 s\'il est répété aussi');

			$this->command($lines, '2022', NULL);
			$output = implode("\n", $this->output);

			$this->assertEquals([TRUE, $count === 1], [str_contains($output, 'le résultat à affecter') and str_contains($output, 'écriture 2 : 12000000 3 000,00'), str_contains($output, 'écriture 3 : 10820000 8 500,00')], 'la ligne de commande aussi : '.$output);

		}

		$gaps = $this->checkOwner([...$owner, ...$sale], 'le virement du 108 seul');

		$this->assertEquals([['10820000', 8500.0, '3', '2022-01-01', -3000.0]], array_map(fn(array $line) => [$line['account'], $line['amount'], $line['number'], $line['date'], $line['balance']], $gaps['owner']), 'la mention a le compte, le montant, l\'écriture, la date et le solde');

		$this->deposit([...$owner, ...$sale], '2022');
		$html = $this->getTunnel();

		foreach(['10820000', \util\TextUi::money(8500), \util\TextUi::money(3000), 'déjà viré à la clôture', 'restent à importer ou à saisir', 'retirez ce fichier'] as $text) {
			$this->assertTrue(str_contains(html_entity_decode($html, ENT_QUOTES), html_entity_decode($text, ENT_QUOTES)), 'l\'étape Exercices dit '.$text);
		}

	}

	/** Le doublon du 108 importé malgré la mention : la clôture vire le net, et les soldes sont ceux du fichier sans doublon. */
	public function testOwnerRepeatedClosed(): void {
		$this->checkOwnerClosed([['3', '20220101', '10820000', '10120000', 8500.0]]);
	}

	public function testOwnerNotRepeatedClosed(): void {
		$this->checkOwnerClosed([]);
	}

	private function checkOwnerClosed(array $repeated): void {

		$eFinancialYear = $this->createOpened();

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([['2', '20220615', '10810000', '51200000', 700.0], ...$repeated]), '2022'));

		$this->assertEquals(array_column($repeated, 4), array_column($this->mentions, 'amount'), 'seul le doublon est signalé');
		$this->assertEquals(array_sum(array_column($repeated, 4)) - 2300.0, $this->getBalances($eFinancialYear, '2022-12-31')['108'], 'le 108 avant la clôture');

		$this->eStructure['eFinancialYear'] = FinancialYearLib::getById($eFinancialYear['id']);

		$fw = new \FailWatch();
		$this->assertTrue(ClosingLib::closeFinancialYear($this->eStructure, $this->eStructure['eFinancialYear']), '2022 se clôt '.json_encode($fw->get()));

		$this->assertEquals(['101' => -10800.0, '108' => 0.0, '12' => 0.0, '445' => 0.0, '512' => 11000.0], $this->getBalances($eFinancialYear, '2022-12-31'), 'les soldes de clôture, avec ou sans doublon');

	}

	/** Un fichier juste dont le virement a le montant de l'an dernier : il s'importe, avec la mention. */
	public function testOwnerAccepted(): void {

		$eFinancialYear = $this->createDrawnMonthly();
		$drawings = $this->getDrawings();
		$december = array_slice($drawings, 22);
		$november = array_slice($drawings, 0, 22);
		$repeated = ['OD', 'OD', '2', '20220101'];

		$this->checkOwner([...$november, ...$this->getTransfer('20221231')], 'décembre dans un autre fichier');
		$this->checkOwner($this->getTransfer('20221231'), 'le virement déposé avant les prélèvements');
		$this->checkOwner([...$drawings, ...$this->getTransfer('20221130')], 'daté du 30/11');
		$this->checkOwner([...$drawings, ...$this->getTransfer('20221201')], 'daté du 01/12');

		$duplicate = [[...$repeated, '10120000', 1500.0, 0.0], [...$repeated, '10800000', 0.0, 1500.0]];
		$cancel = fn(string $date) => [['OD', 'OD', '3', $date, '10800000', 1500.0, 0.0], ['OD', 'OD', '3', $date, '10120000', 0.0, 1500.0]];

		$this->checkMentioned([...$duplicate, ...$cancel('20220115'), ...$drawings, ...$this->getTransfer('20221231')], 'doublon annulé en janvier');
		$this->checkMentioned([
			...$duplicate, ...$cancel('20220630'),
			['OD', 'OD', '4', '20220915', '10800000', 9000.0, 0.0], ['OD', 'OD', '4', '20220915', '51200000', 0.0, 9000.0],
			['OD', 'OD', '5', '20221231', '10120000', 9000.0, 0.0], ['OD', 'OD', '5', '20221231', '10800000', 0.0, 9000.0],
		], 'doublon annulé en juin, 9 000 € prélevés et virés');

		foreach(array_chunk($november, 2) as $lines) {
			$this->insertLines($eFinancialYear, \journal\JournalSetting::HASH_LETTER_WRITE, $lines);
		}

		$this->checkOwner($this->getTransfer('20221231'), 'décembre pas encore saisi');

		$this->launch('2022', NULL, $this->deposit($this->getTransfer('20221231'), '2022'));
		$this->launch('2022', NULL, $this->deposit($december, '2022'));

		$this->assertEquals(self::EXPECTED_DRAWN, $this->getBalances($eFinancialYear, '2022-12-31'), 'décembre importé, les prélèvements sont virés une fois');

	}

	/** Le troisième trimestre attend dans le lot, le quatrième arrive avec le virement, le premier semestre n'est pas déposé. */
	public function testOwnerAcceptedWaiting(): void {

		$this->createDrawnMonthly();
		$drawings = $this->getDrawings();

		$this->deposit(array_slice($drawings, 12, 6), '2022');

		$this->checkOwner([...array_slice($drawings, 18), ...$this->getTransfer('20221231')], 'le quatrième trimestre');

	}

	/** L'affectation annulée puis refaite n'est passée qu'une fois : le fichier, ou OTF et le fichier. */
	public function testResultCancelled(): void {

		$eFinancialYear = $this->createOpened();
		$cancel = ['2', '20220115', '10120000', '12000000', 3000.0];
		$allocation = ['3', '20220630', '12000000', '10120000', 3000.0];

		$this->assertEquals(NULL, ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([$cancel, $allocation])))['refusal'], 'annulée et refaite par le fichier');
		$this->assertEquals('repeated', ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([$allocation])))['refusal'], 'refaite sans être annulée, elle est refusée');

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([
			['2', '20220101', '12000000', '10120000', 3000.0],
			['8', '20221231', '12000000', '60110000', 5000.0],
			['9', '20221231', '10120000', '12000000', 3000.0],
		])));

		$this->assertEquals([NULL, ['2022-01-01']], [$gaps['refusal'], array_column($gaps['moved'], 'date')], 'annulée en fin d\'année, quand la perte de l\'exercice est au 12');

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([$cancel, $allocation]), '2022'));

		$this->assertEquals([0.0, -11500.0 + 3000.0], [$this->getBalances($eFinancialYear, '2022-12-30')['12'], $this->getBalances($eFinancialYear, '2022-12-30')['101']], 'le 12 est soldé une fois');

	}

	/** Le fichier s'importe, et la mention dit que le montant est celui déjà viré. */
	private function checkOwner(array $lines, string $label): array {

		$gaps = $this->checkMentioned($lines, $label);

		$this->assertTrue($gaps['owner'] !== [], $label.' : le montant déjà viré');

		return $gaps;

	}

	private function checkMentioned(array $lines, string $label): array {

		$eImport = new Import(['createdBy' => $this->eUser]);

		$this->assertEquals([], $this->read($lines, '2022', $eImport), $label.' : le fichier est accepté');

		$gaps = $eImport['openingGaps'];

		$this->assertTrue([...$gaps['owner'], ...$gaps['moved']] !== [], $label.' : il est signalé');

		return $gaps;

	}

	/**
	 * Le virement que OTF a déjà passé, découpé et daté autrement, ou vers un autre compte de capitaux propres. L'ouverture
	 * laisse 3 000 € au crédit du 108 et rien au 12.
	 */
	public function testTransferRepeated(): void {

		$eFinancialYear = $this->createOpened();

		foreach([
			'une écriture par sous-compte' => [[['2', '20220101', '10820000', '10120000', 10000.0], ['3', '20220101', '10120000', '10810000', 1500.0]], 2],
			'une seule écriture à plusieurs lignes, frais compris' => [[['2', '20220101', '10820000', '10120000', 10000.0], ['2', '20220101', '10120000', '10810000', 1500.0], ['2', '20220101', '62700000', '51200000', 12.0]], 2],
			'sur deux jours' => [[['2', '20220101', '10820000', '10120000', 5000.0], ['3', '20220102', '10800000', '10120000', 3500.0]], 2],
			'un sous-compte par jour' => [[['2', '20220101', '10820000', '10120000', 10000.0], ['3', '20220102', '10120000', '10810000', 1500.0]], 2],
			'sur deux jours, dont une part que le solde couvre' => [[['2', '20220101', '10820000', '10120000', 3000.0], ['3', '20220102', '10800000', '10120000', 5500.0]], 2],
			'après un virement que le solde couvre' => [[['2', '20220101', '10800000', '10120000', 3000.0], ['3', '20220131', '10800000', '10120000', 8500.0]], 1],
			'sur deux jours, après un virement que le solde couvre' => [[['2', '20220101', '10800000', '10120000', 3000.0], ['3', '20220102', '10800000', '10120000', 5000.0], ['4', '20220103', '10800000', '10120000', 3500.0]], 2],
			'en entier un autre jour' => [[['2', '20220131', '10800000', '10120000', 8500.0]], 1],
			'avec le résultat affecté au 108' => [[['2', '20220101', '10800000', '10120000', 11500.0]], 1],
			'vers le 106' => [[['2', '20220101', '10800000', '10680000', 8500.0]], 1],
			'vers le 110' => [[['2', '20220101', '10800000', '11000000', 8500.0]], 1],
			'le résultat sur deux jours' => [[['2', '20220101', '12000000', '10120000', 1000.0], ['3', '20220630', '12000000', '10120000', 2000.0]], 2],
			'le résultat affecté au 108, qui n\'en vire rien' => [[['2', '20220101', '12000000', '10800000', 3000.0]], 1],
			'le résultat, après une part et un premier semestre soldé au 12' => [[['2', '20220101', '12000000', '10120000', 1000.0], ['3', '20220630', '70110000', '12000000', 1000.0], ['4', '20220701', '12000000', '10120000', 3000.0]], 2],
			'le résultat, des frais compris' => [[['2', '20220101', '12000000', '10120000', 3000.0], ['2', '20220101', '62700000', '51200000', 12.0]], 1],
		] as $label => [$transfers, $count]) {

			$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines($transfers)));

			$isResult = str_starts_with($transfers[0][2], '12');

			$this->assertEquals($isResult ? ['repeated', $count, 0, []] : [NULL, 0, $count, []], [$gaps['refusal'], count($gaps['repeated']), count($gaps['owner']), $gaps['moved']], $label.' : '.json_encode($gaps));

		}

	}

	/** Un virement qui dépasse le solde sans faire le montant déjà viré se signale, avec sa date et le solde. */
	public function testTransferExceeding(): void {

		$eFinancialYear = $this->createOpened();

		foreach([
			'un autre montant le lendemain' => [[['2', '20220102', '10800000', '10120000', 5000.0]], [['10800000', 5000.0, '2022-01-02', -3000.0]]],
			'un centime de trop' => [[['2', '20220101', '10800000', '10120000', 3000.01]], [['10800000', 3000.01, '2022-01-01', -3000.0]]],
			'une part du résultat' => [[['2', '20220630', '12000000', '10120000', 2000.0]], [['12000000', 2000.0, '2022-06-30', 0.0]]],
			'le résultat dans l\'autre sens' => [[['2', '20220101', '10120000', '12000000', 3000.0]], [['12000000', -3000.0, '2022-01-01', 0.0]]],
			'le même solde à deux dates' => [[['2', '20220101', '10800000', '10120000', 3000.0], ['3', '20220630', '10800000', '10120000', 3000.0]], [['10800000', 3000.0, '2022-06-30', 0.0]]],
			'un seul des sous-comptes' => [[['2', '20220101', '10820000', '10120000', 10000.0]], [['10820000', 10000.0, '2022-01-01', -3000.0]]],
			'à côté d\'un autre virement du même jour' => [[['2', '20220101', '10800000', '10120000', 8500.0], ['3', '20220101', '10800000', '10120000', 200.0]], [['10800000', 8500.0, '2022-01-01', -3000.0], ['10800000', 200.0, '2022-01-01', -3000.0]]],
			'après le montant déjà viré' => [[['2', '20220101', '10800000', '10120000', 8500.0], ['3', '20220630', '10800000', '10120000', 500.0]], [['10800000', 500.0, '2022-06-30', 5500.0]]],
		] as $label => [$transfers, $lines]) {

			$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines($transfers)));

			$this->assertEquals([NULL, $lines], [$gaps['refusal'], array_map(fn(array $line) => [$line['account'], $line['amount'], $line['date'], $line['balance']], $gaps['moved'])], $label);

		}

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([['2', '20220102', '10800000', '10120000', 5000.0]]), '2022'));

		$this->assertEquals(['101' => -13500.0, '108' => 2000.0, '12' => 0.0, '445' => 0.0, '512' => 11700.0], $this->getBalances($eFinancialYear, '2022-12-31'), 'le fichier s\'importe tel quel');

	}

	/** Ce que le solde couvre, ce qui n'est pas un virement et ce qui s'annule passent sans refus ni mention. */
	public function testTransferCovered(): void {

		$eFinancialYear = $this->createOpened();

		foreach([
			'le résultat affecté au 108 par l\'ouverture' => [['2', '20220101', '10800000', '10120000', 3000.0]],
			'un virement et son annulation' => [['2', '20220101', '10800000', '10120000', 8500.0], ['3', '20220101', '10120000', '10800000', 8500.0]],
			'une annulation le lendemain' => [['2', '20220101', '10800000', '10120000', 8500.0], ['3', '20220102', '10120000', '10800000', 8500.0]],
			'd\'un sous-compte à l\'autre' => [['2', '20220101', '10820000', '10810000', 1500.0]],
			'un retrait et un apport' => [['2', '20220101', '10810000', '51200000', 1500.0], ['3', '20220101', '51200000', '10820000', 10000.0]],
			'le virement écrit avant l\'apport du même jour' => [['2', '20220301', '10820000', '10120000', 8500.0], ['3', '20220301', '51200000', '10820000', 8500.0]],
			'la clôture des charges et des produits' => [['8', '20221231', '70110000', '12000000', 200.0]],
			'les apports virés en juin, les prélèvements en décembre' => [
				['2', '20220301', '51200000', '10820000', 2000.0],
				['3', '20220401', '10810000', '51200000', 6000.0],
				['4', '20220630', '10820000', '10120000', 2000.0],
				['5', '20221201', '10810000', '51200000', 1200.0],
				['6', '20221231', '10120000', '10810000', 7200.0],
			],
		] as $label => $transfers) {

			$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines($transfers)));

			$this->assertEquals([NULL, [], [], []], [$gaps['refusal'], $gaps['repeated'], $gaps['owner'], $gaps['moved']], $label);

		}

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([
			['2', '20220615', '51200000', '10820000', 8500.0],
			['3', '20220630', '10820000', '10120000', 8500.0],
		]), '2022'));

		$this->assertEquals([], $this->mentions, 'un apport de juin viré le 30, du montant de l\'an dernier');
		$this->assertEquals(['101' => -17000.0, '108' => -3000.0, '12' => 0.0, '445' => 0.0, '512' => 20200.0], $this->getBalances($eFinancialYear, '2022-12-31'), 'l\'apport est viré une fois');

	}

	/** Les mêmes prélèvements que l'an dernier, virés pour le même montant : le fichier est juste. */
	public function testDrawings(): void {
		$this->checkDrawings(FALSE, FinancialYear::CASH, FALSE);
	}

	public function testDrawingsMonthly(): void {
		$this->checkDrawings(TRUE, FinancialYear::CASH, TRUE);
	}

	public function testDrawingsAccrual(): void {
		$this->checkDrawings(FALSE, FinancialYear::ACCRUAL, TRUE);
	}

	private function checkDrawings(bool $isMonthly, string $accountingType, bool $hasVat): void {

		$this->setVat($hasVat);

		$lines2021 = self::LINES_2021;
		$lines2021[1][4] = '10120000';
		$lines2021[2][4] = '10800000';

		$eFinancialYear = $this->createOpened($lines2021, $accountingType);

		$this->assertEquals(['101' => -8500.0, '108' => -3000.0, '12' => 0.0, '445' => 0.0, '512' => 11500.0], $this->getBalances($eFinancialYear, '2022-01-01'), 'les 1 500 € de 2021 sont virés');

		$drawings = [];
		$transfers = [];

		for($month = 1; $month <= 12; $month++) {

			$date = '2022'.str_pad((string)$month, 2, '0', STR_PAD_LEFT);
			$drawings[] = [(string)(10 + $month), $date.'15', '10800000', '51200000', 125.0];
			$transfers[] = [(string)(30 + $month), $date.'28', '10120000', '10800000', 125.0];

		}

		if($isMonthly === FALSE) {
			$transfers = [['31', '20221231', '10120000', '10800000', 1500.0]];
		}

		$this->checkOwner($this->getTransferLines([...$drawings, ['31', '20220101', '10120000', '10800000', 1500.0]]), 'le même virement au premier jour');

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([...$drawings, ...$transfers]), '2022'));

		$this->assertEquals([], $this->mentions, 'rien n\'est signalé');
		$this->assertEquals(['101' => -7000.0, '108' => -3000.0, '12' => 0.0, '445' => 0.0, '512' => 10200.0], $this->getBalances($eFinancialYear, '2022-12-31'), 'les prélèvements sont virés une fois');

	}

	/** Des prélèvements tenus au 1081 et virés par le 10800000, du montant de l'an dernier : le fichier est juste. */
	public function testOwnerWhole(): void {

		$eFinancialYear = $this->createDrawn();
		$drawing = ['2', '20220615', '10810000', '51200000', 8500.0];

		$this->checkOwner($this->getTransferLines([$drawing, ['3', '20220101', '10120000', '10800000', 8500.0]]), 'le même virement au premier jour');

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([$drawing, ['3', '20221231', '10120000', '10800000', 8500.0]]), '2022'));

		$this->assertEquals([], $this->mentions, 'rien n\'est signalé');
		$this->assertEquals(['101' => 7000.0, '108' => -3000.0, '12' => 0.0, '445' => 0.0, '512' => -3800.0], $this->getBalances($eFinancialYear, '2022-12-31'), 'les prélèvements sont virés une fois');

	}

	/** Des prélèvements de l'année plus grands que le virement le couvrent, même au montant de l'an dernier. */
	public function testOwnerWholeUnsettled(): void {

		$eFinancialYear = $this->createDrawn();

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([
			['2', '20220615', '10810000', '51200000', 9000.0],
			['3', '20221231', '10120000', '10800000', 8500.0],
		]), '2022'));

		$this->assertEquals([], $this->mentions, 'rien n\'est signalé');
		$this->assertEquals(['101' => 7000.0, '108' => -2500.0, '12' => 0.0, '445' => 0.0, '512' => -4300.0], $this->getBalances($eFinancialYear, '2022-12-31'), 'le fichier s\'importe tel quel');

	}

	/** Une même somme ne justifie qu'un virement, par le 10800000 ou par le 1081. */
	public function testOwnerWholeOnce(): void {

		$eFinancialYear = $this->createDrawn();

		foreach([
			'par le 10800000 puis par le 1081' => [8500.0, [['20220630', '10800000', 8500.0], ['20221231', '10810000', 8500.0]], ['2022-12-31']],
			'par le 1081 puis par le 10800000' => [8500.0, [['20220630', '10810000', 8500.0], ['20221231', '10800000', 8500.0]], ['2022-12-31']],
			'par les deux le même jour' => [8500.0, [['20221231', '10800000', 8500.0], ['20221231', '10810000', 8500.0]], ['2022-12-31', '2022-12-31']],
			'plus que les prélèvements' => [8000.0, [['20221231', '10800000', 8500.0]], ['2022-12-31']],
			'un autre montant que l\'an dernier' => [7000.0, [['20221231', '10800000', 6000.0]], []],
		] as $label => [$drawn, $transfers, $dates]) {

			$lines = [['2', '20220615', '10810000', '51200000', $drawn]];

			foreach($transfers as $position => [$date, $account, $amount]) {
				$lines[] = [(string)(3 + $position), $date, '10120000', $account, $amount];
			}

			$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines($lines)));

			$this->assertEquals([NULL, $dates], [$gaps['refusal'], array_column([...$gaps['owner'], ...$gaps['moved']], 'date')], $label);

		}

	}

	/** Les apports du 1082 virés en juin, les prélèvements du 1081 en décembre. */
	public function testOwnerDates(): void {

		$this->setVat(FALSE);

		$eFinancialYear = $this->createOpened(accountingType: FinancialYear::ACCRUAL);

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([
			['2', '20220301', '51200000', '10820000', 2000.0],
			['3', '20220401', '10810000', '51200000', 6000.0],
			['4', '20220630', '10820000', '10120000', 2000.0],
			['5', '20221201', '10810000', '51200000', 1200.0],
			['6', '20221231', '10120000', '10810000', 7200.0],
		]), '2022'));

		$this->assertEquals([], $this->mentions, 'rien n\'est signalé');
		$this->assertEquals(['101' => -3300.0, '108' => -3000.0, '12' => 0.0, '445' => 0.0, '512' => 6500.0], $this->getBalances($eFinancialYear, '2022-12-31'), 'chaque numéro est viré une fois');

	}

	/** Le doublon du premier jour annulé en juin, quand le solde couvre l'annulation : les comptes sont justes, il se signale. */
	public function testTransferCancelled(): void {

		$eFinancialYear = $this->createOpened();

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([
			['2', '20220101', '10820000', '10120000', 8500.0],
			['3', '20220301', '10810000', '51200000', 9000.0],
			['4', '20220630', '10120000', '10820000', 8500.0],
		]), '2022'));

		$this->assertEquals([['10820000', '2022-01-01']], array_map(fn(array $line) => [$line['account'], $line['date']], $this->mentions), 'le virement en trop, sous son numéro');
		$this->assertEquals(['101' => -8500.0, '108' => 6000.0, '12' => 0.0, '445' => 0.0, '512' => 2700.0], $this->getBalances($eFinancialYear, '2022-12-31'), 'le virement et son annulation');

	}

	/** Les prélèvements dans un premier fichier, leur virement dans un second, le premier déjà importé. */
	public function testOtherFileImported(): void {

		$eFinancialYear = $this->createDrawnMonthly();

		$this->launch('2022', NULL, $this->deposit($this->getDrawings(), '2022'));

		$this->checkTransferFile($eFinancialYear);

	}

	/** Les mêmes, le premier fichier en attente dans le lot. */
	public function testOtherFileWaiting(): void {

		$eFinancialYear = $this->createDrawnMonthly();

		$eImport = $this->deposit($this->getDrawings(), '2022');
		$eImportTransfer = $this->deposit($this->getTransfer('20221231'), '2022');

		$this->assertEquals([], $this->mentions, 'le virement est couvert par l\'autre fichier');
		$this->checkOwner([...$this->getTransfer('20221231'), ...array_slice(self::LINES_2022, 8)], 'un troisième fichier le vire une seconde fois');

		$this->prepare('2022', NULL);

		foreach([$eImport, $eImportTransfer] as $eImportWaiting) {
			$this->assertTrue(ImportLib::treatImport($this->eStructure, ImportLib::getById($eImportWaiting['id'])), 'le fichier est écrit');
		}

		$this->assertEquals(self::EXPECTED_DRAWN, $this->getBalances($eFinancialYear, '2022-12-31'), 'les prélèvements sont virés une fois');

	}

	/** Les mêmes, les prélèvements déjà dans les comptes par le rapprochement de la banque ou une saisie. */
	public function testDrawingsWritten(): void {

		$eFinancialYear = $this->createDrawnMonthly();

		foreach(array_chunk($this->getDrawings(), 2) as $lines) {
			$this->insertLines($eFinancialYear, \journal\JournalSetting::HASH_LETTER_WRITE, $lines);
		}

		$this->checkTransferFile($eFinancialYear);

	}

	private function checkTransferFile(FinancialYear $eFinancialYear): void {

		$this->checkOwner($this->getTransfer('20221130'), 'avant le dernier prélèvement, le virement dépasse');

		$this->launch('2022', NULL, $this->deposit($this->getTransfer('20221231'), '2022'));

		$this->assertEquals([], $this->mentions, 'rien n\'est signalé');
		$this->assertEquals(self::EXPECTED_DRAWN, $this->getBalances($eFinancialYear, '2022-12-31'), 'les prélèvements sont virés une fois');

		$this->checkOwner($this->getTransfer('20221230'), 'un autre fichier le vire une seconde fois');

	}

	/** Deux fichiers du lot virent la même somme le même jour : seul le second est signalé. */
	public function testOtherFileSameDay(): void {

		$this->createDrawnMonthly();

		$this->deposit([...$this->getDrawings(), ...$this->getTransfer('20221231')], '2022');

		$this->checkOwner([...$this->getTransfer('20221231'), ...array_slice(self::LINES_2022, 8)], 'le second fichier');

		// Un autre montant, et les deux fichiers sont dans le lot
		$this->deposit([['OD', 'OD', '41', '20221231', '10120000', 1600.0, 0.0], ['OD', 'OD', '41', '20221231', '10800000', 0.0, 1600.0], ...array_slice(self::LINES_2022, 8)], '2022');

		$gaps = ImportLib::getLot()->getColumn('openingGaps');

		$this->assertEquals([NULL, NULL], array_column($gaps, 'refusal'), 'aucun refus');
		$this->assertEquals([0, 1], array_map(fn(array $gap) => count($gap['moved']), $gaps), 'seul le second est signalé');

	}

	/** Le premier fichier a les à-nouveaux et leurs virements, le second refait un virement. */
	public function testOtherFileWithOpening(): void {

		$eFinancialYear = $this->createOpened();

		$eImport = $this->deposit(self::LINES_2022, '2022');

		$gaps = $this->read($this->getTransferLines([['5', '20220102', '12000000', '10120000', 3000.0]]), '2022')['content.opening']['items'][0][1] ?? [];

		$this->assertEquals(['repeated', '12000000', 0.0], [$gaps['refusal'] ?? NULL, $gaps['repeated'][0]['account'] ?? NULL, $gaps['repeated'][0]['balance'] ?? NULL], 'le 12 est déjà soldé par le premier fichier');

		$owner = $this->getTransferLines([['5', '20220102', '10800000', '10120000', 8500.0]]);

		$this->assertEquals([['10800000', 0.0]], array_map(fn(array $line) => [$line['account'], $line['balance']], $this->checkOwner($owner, 'le 108')['owner']), 'le 108 aussi');

		$this->launch('2022', Import::REPLACE, $eImport);

		$this->assertEquals(self::EXPECTED, $this->getBalances($eFinancialYear, '2022-01-01'), 'le premier fichier s\'importe');
		$this->checkOwner($owner, 'le 108 reste signalé après lui');

	}

	/** Les à-nouveaux du premier fichier n'ont pas le 108 de la clôture : le montant déjà viré est le leur. */
	public function testOtherFileWithOtherOpening(): void {

		$this->createOpened();

		$lines = self::LINES_2022;
		$lines[2][6] = 9500.0;
		$lines[4][5] = 9500.0;
		$lines[7][6] = 11000.0;
		$lines[] = ['ODB', 'OD Bilan', '1', '20220101', '10120000', 0.0, 500.0];

		$this->deposit($lines, '2022');

		$this->checkOwner($this->getTransferLines([['5', '20220102', '10800000', '10120000', 8000.0]]), 'les 8 000 € du premier fichier virés une seconde fois');

	}

	/** 1 500 € prélevés au 10800000 en 2021 et virés par la clôture. */
	private function createDrawnMonthly(): FinancialYear {

		$lines2021 = self::LINES_2021;
		$lines2021[1][4] = '10120000';
		$lines2021[2][4] = '10800000';

		return $this->createOpened($lines2021);

	}

	/** Les mêmes 1 500 € en 2022, un prélèvement par mois. */
	private function getDrawings(): array {

		$lines = [];

		for($month = 1; $month <= 12; $month++) {
			$date = '2022'.str_pad((string)$month, 2, '0', STR_PAD_LEFT).'15';
			$lines[] = ['OD', 'OD', (string)(10 + $month), $date, '10800000', 125.0, 0.0];
			$lines[] = ['OD', 'OD', (string)(10 + $month), $date, '51200000', 0.0, 125.0];
		}

		return $lines;

	}

	private function getTransfer(string $date): array {

		return [
			['OD', 'OD', '31', $date, '10120000', 1500.0, 0.0],
			['OD', 'OD', '31', $date, '10800000', 0.0, 1500.0],
		];

	}

	/** À l'engagement et sans TVA, 8 500 € prélevés au 1081 en 2021 et virés par la clôture, 3 000 € de résultat au 108. */
	private function createDrawn(): FinancialYear {

		$this->setVat(FALSE);

		$lines2021 = self::LINES_2021;
		$lines2021[1][4] = '10120000';
		$lines2021[2][5] = 8500.0;
		$lines2021[3][6] = 8500.0;

		$eFinancialYear = $this->createOpened($lines2021, FinancialYear::ACCRUAL);

		$this->assertEquals(['101' => -1500.0, '108' => -3000.0, '12' => 0.0, '445' => 0.0, '512' => 4500.0], $this->getBalances($eFinancialYear, '2022-01-01'), 'l\'ouverture de 2022');

		return $eFinancialYear;

	}

	/** Une perte est au débit du 12 : la virer une seconde fois passe au crédit. */
	public function testLossRepeated(): void {

		$lines2021 = self::LINES_2021;
		$lines2021[6][5] = 5000.0;
		$lines2021[7][6] = 5000.0;

		$eFinancialYear = $this->createOpened($lines2021);

		$this->assertEquals(['101' => -8500.0, '108' => 1000.0, '12' => 0.0, '445' => 0.0, '512' => 7500.0], $this->getBalances($eFinancialYear, '2022-01-01'), 'l\'ouverture affecte la perte');

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([['2', '20220101', '10120000', '12900000', 1000.0]])));

		$this->assertEquals(['repeated', -1000.0], [$gaps['refusal'], $gaps['repeated'][0]['amount'] ?? NULL], 'la perte virée du 129');

	}

	/** En société, l'affectation votée en juin trouve son résultat au 12 ; saisie dans Ouvretaferme, elle est répétée. */
	public function testCompanyAllocation(): void {

		$eFinancialYear = $this->createCompany();

		// L'à-nouveau d'un acompte sur dividendes, inséré : la clôture refuse un exercice dont le 12 n'est pas soldé
		$this->insertLines($eFinancialYear, \journal\JournalSetting::HASH_LETTER_RETAINED, [
			['ODB', 'OD Bilan', '1', '20220101', '12090000', 1000.0, 0.0],
			['ODB', 'OD Bilan', '1', '20220101', '51200000', 0.0, 1000.0],
		]);

		$this->assertEquals(-2000.0, $this->getBalances($eFinancialYear, '2022-01-01')['12'], 'le résultat et son acompte');

		$allocation = [
			['OD', 'OD', '2', '20220630', '12000000', 3000.0, 0.0],
			['OD', 'OD', '2', '20220630', '12090000', 0.0, 1000.0],
			['OD', 'OD', '2', '20220630', '10610000', 0.0, 500.0],
			['OD', 'OD', '2', '20220630', '45700000', 0.0, 1500.0],
		];
		$advance = [
			['OD', 'OD', '4', '20220915', '12090000', 400.0, 0.0],
			['OD', 'OD', '4', '20220915', '51200000', 0.0, 400.0],
		];
		$sale = array_slice(self::LINES_2022, 8);

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent([...$allocation, ...$advance, ...$sale]));

		$this->assertEquals([NULL, []], [$gaps['refusal'], $gaps['moved']], 'l\'affectation de juin et l\'acompte de septembre');

		// L'affectation de l'assemblée, comme ResultAllocationLib l'écrit
		$this->insertLines($eFinancialYear, \journal\JournalSetting::HASH_LETTER_ALLOCATION.\journal\JournalSetting::HASH_LETTER_RETAINED, $allocation);

		foreach(['20220630', '20220515'] as $date) {

			$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent([...array_map(fn(array $line) => array_replace($line, [3 => $date]), $allocation), ...$advance, ...$sale]));

			$this->assertEquals(['repeated', [['12000000', 3000.0], ['12090000', -1000.0], ['45700000', -1500.0]]], [$gaps['refusal'], array_map(fn(array $line) => [$line['account'], $line['amount']], $gaps['repeated'])], 'la même au '.$date.' est refusée, dividende compris');

		}

	}

	/** Le 108 viré vers un autre compte que le 101, du montant déjà viré : il se signale, que le solde le couvre ou non. */
	public function testOwnerToReserves(): void {
		$this->checkOwnerElsewhere('10680000', FALSE, TRUE);
	}

	public function testOwnerToReservesCovered(): void {
		$this->checkOwnerElsewhere('10680000', TRUE, TRUE);
	}

	public function testOwnerToAssociate(): void {
		$this->checkOwnerElsewhere('45510000', FALSE, TRUE);
	}

	public function testOwnerToAssociateCovered(): void {
		$this->checkOwnerElsewhere('45510000', TRUE, TRUE);
	}

	public function testOwnerToCapitalCovered(): void {
		$this->checkOwnerElsewhere('10120000', TRUE, FALSE);
	}

	private function checkOwnerElsewhere(string $account, bool $isCovered, bool $isMentioned): void {

		$eFinancialYear = $this->createOpened();
		$prefix = substr($account, 0, 3);
		$before = $this->sumAccount($eFinancialYear, $prefix);

		$contribution = $isCovered ? [['2', '20220301', '51200000', '10820000', 12000.0]] : [];

		$eImport = $this->deposit($this->getTransferLines([...$contribution, ['3', '20220630', '10820000', $account, 8500.0]]), '2022');

		$this->assertEquals($isMentioned ? [['10820000', 8500.0, '2022-06-30', $isCovered ? -15000.0 : -3000.0]] : [], array_map(fn(array $line) => [$line['account'], $line['amount'], $line['date'], $line['balance']], $this->mentions), 'la mention, une fois, avec le solde avant le virement');

		$this->launch('2022', NULL, $eImport);

		$this->assertEquals([$isCovered ? -6500.0 : 5500.0, $before - 8500.0], [$this->getBalances($eFinancialYear, '2022-12-31')['108'], $this->sumAccount($eFinancialYear, $prefix)], 'le fichier s\'importe tel quel');

	}

	/** La vente de l'année, un retrait et un apport du montant déjà viré ne virent rien vers un autre compte. */
	public function testOwnerElsewhereNothing(): void {

		$eFinancialYear = $this->createOpened();

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([
			['2', '20220301', '10810000', '51200000', 8500.0],
			['3', '20220401', '51200000', '10820000', 8500.0],
		])));

		$this->assertEquals([], $gaps['owner'], 'un retrait et un apport');

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([
			['2', '20220301', '51200000', '10820000', 12000.0],
			['3', '20220401', '10800000', '10680000', 8500.0],
			['4', '20220501', '10680000', '10800000', 8500.0],
		])));

		$this->assertEquals([], $gaps['owner'], 'un virement au 106 et son annulation');

	}

	/** La part d'un associé répétée seule : refus quand le 12 ne la couvre pas, vers le 457 comme vers le 455. */
	public function testShareRepeated(): void {

		foreach(['45700000', '45510000'] as $position => $account) {

			if($position === 0) {
				$eFinancialYear = $this->createCompany();
			}

			$this->insertLines($eFinancialYear, \journal\JournalSetting::HASH_LETTER_ALLOCATION.\journal\JournalSetting::HASH_LETTER_RETAINED, [
				['OD', 'OD', '2', '20220630', '12000000', 1500.0, 0.0],
				['OD', 'OD', '2', '20220630', $account, 0.0, 900.0],
				['OD', 'OD', '2', '20220630', '10610000', 0.0, 600.0],
			]);

		}

		foreach(['45700000', '45510000'] as $account) {

			$lines = $this->getTransferLines([['5', '20220915', '12000000', $account, 900.0]]);
			$problems = $this->read($lines, '2022');
			$gaps = $problems['content.opening']['items'][0][1] ?? [];

			$this->assertEquals(['repeated', [['12000000', 900.0], [$account, -900.0]], []], [$gaps['refusal'] ?? NULL, array_map(fn(array $line) => [$line['account'], $line['amount']], $gaps['repeated'] ?? []), $gaps['moved'] ?? NULL], $account.' est refusé');
			$this->assertTrue(str_contains(html_entity_decode(new ImportUi()->getProblems('fichier.txt', $problems), ENT_QUOTES), 'contient cette annulation'), 'le refus dit quoi faire d\'une affectation annulée');

			$this->command($lines, '2022', NULL);
			$this->assertTrue(str_contains(implode("\n", $this->output), 'contient cette annulation'), 'la ligne de commande aussi : '.implode(' / ', $this->output));

		}

		$cancelled = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([['5', '20220715', '45700000', '12000000', 900.0], ['6', '20220915', '12000000', '45700000', 900.0]])));

		$this->assertEquals([NULL, []], [$cancelled['refusal'], $cancelled['shared']], 'annulée puis refaite');

		$repaired = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([['5', '20220715', '12000000', '45700000', 900.0], ['6', '20220915', '45700000', '12000000', 900.0]])));

		$this->assertEquals([NULL, []], [$repaired['refusal'], $repaired['shared']], 'répétée puis annulée');

		$other = $this->getTransferLines([['5', '20220915', '12000000', '45700000', 800.0]]);

		$this->launch('2022', NULL, $this->deposit($other, '2022'));

		$this->assertEquals([[800.0, '2022-09-15', 0.0]], array_map(fn(array $line) => [$line['amount'], $line['date'], $line['balance']], $this->mentions), 'un autre montant se signale');
		$this->assertEquals([800.0, -1700.0], [$this->sumAccount($eFinancialYear, '12'), $this->sumAccount($eFinancialYear, '457')], 'et s\'importe');

	}

	/** Deux associés à parts égales dans une même affectation n'en répètent aucune. */
	public function testSharesEqual(): void {

		$eFinancialYear = $this->createCompany();

		$this->launch('2022', NULL, $this->deposit([
			['OD', 'OD', '2', '20220630', '12000000', 3000.0, 0.0],
			['OD', 'OD', '2', '20220630', '45700000', 0.0, 900.0],
			['OD', 'OD', '2', '20220630', '45700000', 0.0, 900.0],
			['OD', 'OD', '2', '20220630', '10610000', 0.0, 1200.0],
			...array_slice(self::LINES_2022, 8),
		], '2022'));

		$this->assertEquals([[], []], [$this->mentions, $this->shared], 'rien n\'est signalé');
		$this->assertEquals([0.0, -1800.0], [$this->sumAccount($eFinancialYear, '12'), $this->sumAccount($eFinancialYear, '457')], 'les deux parts');

	}

	/** Deux parts égales du même fichier : une mention quand le résultat du cabinet dépasse le 12, sans refus. */
	public function testSharesSameFile(): void {
		$this->checkSharesSameFile('', '');
	}

	public function testSharesSameFileAncillary(): void {
		$this->checkSharesSameFile('ASSOA', 'ASSOB');
	}

	private function checkSharesSameFile(string $first, string $second): void {

		$eFinancialYear = $this->createCompany();
		$lines = [...$this->getShare('2', '20220630', 1500.25, $first), ...$this->getShare('3', '20220630', 1500.25, $second), ...array_slice(self::LINES_2022, 8)];

		$this->launch('2022', NULL, $this->deposit($lines, '2022'));

		$this->assertEquals([[1500.25, -3000.0], [1500.25, -3000.0]], array_map(fn(array $line) => [$line['amount'], $line['balance']], $this->mentions), 'les deux virements du jour, contre un 12 à 3 000 €');
		$this->assertEquals([], $this->shared, 'aucune part répétée');
		$this->assertEquals([0.5, -3000.5], [$this->sumAccount($eFinancialYear, '12'), $this->sumAccount($eFinancialYear, '455')], 'les deux parts sont écrites');

	}

	/** Le résultat de l'année réparti le 31/12 comme celui de juin, sans écriture de clôture, puis des avances mensuelles. */
	public function testSharesSameFileLater(): void {

		$eFinancialYear = $this->createCompany();

		$lines = [];

		foreach([['2', '20220630'], ['3', '20221231']] as [$number, $date]) {
			array_push($lines, ...$this->getShare($number, $date, 1500.0, 'ASSOA'), ...$this->getShare($number, $date, 1500.0, 'ASSOB'));
		}

		$this->launch('2022', NULL, $this->deposit([...$lines, ...array_slice(self::LINES_2022, 8)], '2022'));

		$this->assertEquals(['2022-12-31'], array_values(array_unique(array_column($this->mentions, 'date'))), 'les parts du 31/12 dépassent le 12');
		$this->assertEquals([3000.0, -6000.0], [$this->sumAccount($eFinancialYear, '12'), $this->sumAccount($eFinancialYear, '455')], 'elles s\'importent');

	}

	public function testSharesMonthly(): void {

		$eFinancialYear = $this->createCompany();
		$lines = [];

		for($month = 1; $month <= 12; $month++) {
			array_push($lines, ...$this->getShare((string)(10 + $month), '2022'.str_pad((string)$month, 2, '0', STR_PAD_LEFT).'15', 100.0));
		}

		$this->launch('2022', NULL, $this->deposit([...$lines, ...array_slice(self::LINES_2022, 8)], '2022'));

		$this->assertEquals([[], []], [$this->mentions, $this->shared], 'le 12 les couvre');
		$this->assertEquals([-1800.0, -1200.0], [$this->sumAccount($eFinancialYear, '12'), $this->sumAccount($eFinancialYear, '455')], 'douze avances');

	}

	/** L'auxiliaire distingue deux associés quand les deux côtés en ont un ; une écriture des comptes n'en a pas. */
	public function testShareAncillary(): void {

		$this->createCompany();

		$this->deposit([...$this->getShare('2', '20220630', 1500.25, 'ASSOA'), ...array_slice(self::LINES_2022, 8)], '2022');

		foreach([['ASSOA', 'repeated'], ['', 'repeated'], ['ASSOB', NULL]] as [$ancillary, $refusal]) {

			$eImport = new Import(['createdBy' => $this->eUser]);
			$this->read($this->getShare('3', '20220701', 1500.25, $ancillary), '2022', $eImport);

			$this->assertEquals([$refusal, []], [$eImport['openingGaps']['refusal'], $eImport['openingGaps']['shared']], 'auxiliaire « '.$ancillary.' » contre un autre fichier en attente');

		}

	}

	/** Une part déjà dans les comptes, saisie à la main ou importée, se refuse avec ou sans auxiliaire. */
	public function testShareWritten(): void {

		$eFinancialYear = $this->createCompany();

		$this->insertLines($eFinancialYear, \journal\JournalSetting::HASH_LETTER_WRITE, $this->getShare('2', '20220630', 1500.25));

		foreach(['', 'ASSOA'] as $ancillary) {
			$this->assertEquals('repeated', $this->read($this->getShare('3', '20220701', 1500.25, $ancillary), '2022')['content.opening']['items'][0][1]['refusal'] ?? NULL, 'saisie à la main, auxiliaire « '.$ancillary.' »');
		}

	}

	/** Un associé par fichier, sans auxiliaire, le 12 dépassé de 0,50 € : rien ne le distingue d'un doublon, le refus dit quoi faire. */
	public function testShareImported(): void {

		$eFinancialYear = $this->createCompany();
		$sale = array_slice(self::LINES_2022, 8);

		$eImport = $this->launch('2022', NULL, $this->deposit([...$this->getShare('2', '20220630', 1500.25), ...$sale], '2022'));

		$problems = $this->read($this->getShare('3', '20220630', 1500.25), '2022');

		$this->assertEquals('repeated', $problems['content.opening']['items'][0][1]['refusal'] ?? NULL, 'le second fichier est refusé');
		$this->assertTrue(str_contains(html_entity_decode(new ImportUi()->getProblems('fichier.txt', $problems), ENT_QUOTES), 'un FEC qui contient les deux parts'), 'la sortie est dite');

		// La sortie, jouée : la première part retirée, un seul fichier a les deux
		ImportLib::withdraw($eImport, ImportLib::getOperations($eImport));

		$this->launch('2022', NULL, $this->deposit([...$this->getShare('2', '20220630', 1500.25), ...$this->getShare('3', '20220630', 1500.25), ...$sale], '2022'));

		$this->assertEquals([0.5, -3000.5], [$this->sumAccount($eFinancialYear, '12'), $this->sumAccount($eFinancialYear, '455')], 'les deux parts, une fois chacune');

	}

	/** Une part du résultat virée du 12 au compte courant d'un associé. */
	private function getShare(string $number, string $date, float $amount, string $ancillary = ''): array {

		return [
			['OD', 'OD', $number, $date, '12000000', $amount, 0.0],
			['OD', 'OD', $number, $date, '45510000', 0.0, $amount, $ancillary],
		];

	}

	/** Une seconde part égale que le 12 couvre s'importe avec une mention ; le 12 se lit sur l'écriture entière. */
	public function testShareCovered(): void {

		$eFinancialYear = $this->createCompany();

		$this->insertLines($eFinancialYear, \journal\JournalSetting::HASH_LETTER_WRITE, [
			['OD', 'OD', '2', '20220630', '12000000', 900.0, 0.0],
			['OD', 'OD', '2', '20220630', '45700000', 0.0, 900.0],
		]);

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent([
			['OD', 'OD', '5', '20220915', '12000000', 2500.0, 0.0],
			['OD', 'OD', '5', '20220915', '45700000', 0.0, 900.0],
			['OD', 'OD', '5', '20220915', '10610000', 0.0, 1600.0],
			...array_slice(self::LINES_2022, 8),
		]));

		$this->assertEquals(['repeated', []], [$gaps['refusal'], $gaps['shared']], 'les 2 100 € du 12 couvrent la part, pas l\'écriture');

		$eImport = $this->deposit($this->getTransferLines([['5', '20220915', '12000000', '45700000', 900.0]]), '2022');

		$this->assertEquals([[], [['12000000', 900.0, -2100.0], ['45700000', -900.0, NULL]]], [$this->mentions, array_map(fn(array $line) => [$line['account'], $line['amount'], $line['balance'] ?? NULL], $this->shared)], 'la seconde part est signalée');
		$this->assertTrue(str_contains(html_entity_decode($this->getTunnel(), ENT_QUOTES), 'qu\'une affectation déjà passée'), 'à l\'étape Exercices');

		$this->launch('2022', NULL, $eImport);

		$this->assertEquals([-1200.0, -1800.0], [$this->sumAccount($eFinancialYear, '12'), $this->sumAccount($eFinancialYear, '457')], 'les deux parts sont écrites');

		$this->command($this->getTransferLines([['7', '20221015', '12000000', '45700000', 900.0]]), '2022', NULL);

		$this->assertTrue(str_contains(implode("\n", $this->output), 'du compte d\'une affectation déjà passée'), 'la ligne de commande la signale : '.implode(' / ', $this->output));

	}

	/** Une perte mise à la charge d'un associé suit la même règle, dans l'autre sens. */
	public function testShareLoss(): void {

		$lines2021 = self::LINES_2021;
		$lines2021[6][5] = 5000.0;
		$lines2021[7][6] = 5000.0;

		$eFinancialYear = $this->createCompany($lines2021);

		$this->assertEquals(1000.0, $this->getBalances($eFinancialYear, '2022-01-01')['12'], 'la perte');

		$this->insertLines($eFinancialYear, \journal\JournalSetting::HASH_LETTER_WRITE, [
			['OD', 'OD', '2', '20220630', '45510000', 400.0, 0.0],
			['OD', 'OD', '2', '20220630', '12900000', 0.0, 400.0],
		]);

		$share = ['5', '20220915', '45510000', '12900000', 400.0];

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([$share]), '2022'));

		$this->assertEquals([['12900000', -400.0], ['45510000', 400.0]], array_map(fn(array $line) => [$line['account'], $line['amount']], $this->shared), 'couverte, elle est signalée');
		$this->assertEquals([200.0, 800.0], [$this->sumAccount($eFinancialYear, '12'), $this->sumAccount($eFinancialYear, '455')], 'et importée');

		$gaps = $this->read($this->getTransferLines([['6', '20221015', '45510000', '12900000', 400.0]]), '2022')['content.opening']['items'][0][1] ?? [];

		$this->assertEquals('repeated', $gaps['refusal'] ?? NULL, 'le 12 dépassé, elle est refusée');

	}

	/** Une société dont l'ouverture de 2022 porte le résultat de 2021 au 12, 3 000 € par défaut. */
	private function createCompany(array $lines2021 = self::LINES_2021): FinancialYear {

		$eFinancialYearPrevious = $this->createFinancialYear('2021', 5710);
		$eFinancialYear = $this->createFinancialYear('2022', 5710);

		$this->launch('2021', NULL, $this->deposit(array_map(fn(array $line) => array_replace($line, [4 => str_starts_with($line[4], '108') ? '10130000' : $line[4]]), $lines2021), '2021'));
		$this->open($eFinancialYearPrevious, $eFinancialYear);

		return FinancialYearLib::getById($eFinancialYear['id']);

	}

	/** Le 108 d'une association porte ses dotations consomptibles, pas le compte de l'exploitant ; son 12 suit la règle. */
	public function testAssociationTransfer(): void {

		$eFinancialYearPrevious = $this->createFinancialYear('2021', \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE);
		$eFinancialYear = $this->createFinancialYear('2022', \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE);

		FinancialYear::model()
			->whereId('IN', [$eFinancialYearPrevious['id'], $eFinancialYear['id']])
			->update(['plan' => FinancialYear::ASSOCIATION]);

		$this->launch('2021', NULL, $this->deposit(array_map(fn(array $line) => array_replace($line, [4 => str_starts_with($line[4], '108') ? '10200000' : $line[4]]), self::LINES_2021), '2021'));
		$this->open($eFinancialYearPrevious, $eFinancialYear);

		$eFinancialYear = FinancialYearLib::getById($eFinancialYear['id']);

		$this->assertTrue($eFinancialYear->isAssociation(), 'l\'exercice est au plan des associations');

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([['2', '20220101', '10200000', '10800000', 8500.0]])));

		$this->assertEquals([NULL, []], [$gaps['refusal'], $gaps['moved']], 'un mouvement au 108');

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($this->getTransferLines([['2', '20220630', '12000000', '11000000', 3000.0], ['3', '20220701', '12000000', '11000000', 3000.0]])));

		$this->assertEquals([NULL, ['2022-07-01']], [$gaps['refusal'], array_column($gaps['moved'], 'date')], 'le 12 viré deux fois');

	}

	/** L'extourne que l'ouverture a passée, écrite aussi par le fichier : elle se signale sur l'écran et en ligne de commande. */
	public function testReversalRepeated(): void {

		$eFinancialYear = $this->createOpenedWithReversal();

		$getLines = fn(string $date, float $amount) => $this->getTransferLines([['2', $date, '40810000', '61600000', $amount]]);

		foreach([
			'la même' => ['20220101', 50.0, 2],
			'un autre montant' => ['20220101', 51.0, 0],
			'un autre jour' => ['20220102', 50.0, 0],
		] as $label => [$date, $amount, $count]) {

			$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($getLines($date, $amount)));

			$this->assertEquals([NULL, $count], [$gaps['refusal'], count($gaps['reversed'])], $label.' : '.json_encode($gaps['reversed']));

		}

		$eImport = $this->deposit($getLines('20220101', 50.0), '2022');

		$this->assertTrue(in_array('exercises', ImportLib::getLotContext($this->eStructure, [])['steps']), 'l\'étape Exercices montre la mention');
		$this->assertTrue(str_contains($this->getTunnel(), '61600000'), 'avec le compte');

		$this->launch('2022', NULL, $eImport);

		$this->assertEquals(-100.0, $this->sumAccount($eFinancialYear, '616'), 'la charge est extournée deux fois, ce que la mention signale');

	}

	/** Le refus du virement répété donne deux sorties, qui mènent toutes deux à un import écrit. */
	public function testRepeatedExits(): void {

		$eFinancialYear = $this->createOpened();
		$opening = $this->getBalances($eFinancialYear, '2022-01-01');

		$this->assertEquals(['content.opening'], array_keys($this->read($this->getTransferLines([['2', '20220101', '12000000', '10120000', 3000.0]]), '2022')), 'le fichier est refusé');

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([]), '2022'));

		$this->assertEquals($opening, $this->getBalances($eFinancialYear, '2022-01-01'), 'sans ces écritures, l\'ouverture de Ouvretaferme reste');

		$lines = array_map(fn(array $line) => array_replace($line, [3 => ($line[3] === '20221231') ? '20221130' : $line[3]]), self::LINES_2022);

		$this->launch('2022', Import::REPLACE, $this->deposit($lines, '2022'));

		$this->assertEquals(self::EXPECTED, $this->getBalances($eFinancialYear, '2022-01-01'), 'avec ses à-nouveaux, ceux du cabinet la remplacent');

	}

	/** Un écart de banque est refusé, et le même exercice sans ses à-nouveaux s'importe sur l'ouverture de Ouvretaferme. */
	public function testClosingExit(): void {

		$eFinancialYear = $this->createOpened();
		$opening = $this->getBalances($eFinancialYear, '2022-01-01');

		$lines = self::LINES_2022;
		$lines[0][5] = 11600.0;
		$lines[2][6] = 10100.0;

		$this->assertEquals('closing', $this->read($lines, '2022')['content.opening']['items'][0][1]['refusal'] ?? NULL, 'l\'écart de banque est refusé');

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([]), '2022'));

		$this->assertEquals($opening, $this->getBalances($eFinancialYear, '2022-01-01'), 'le bilan d\'ouverture reste celui de la clôture');
		$this->assertEquals(11700.0, $this->getBalances($eFinancialYear, '2022-12-31')['512'], 'et la vente du fichier est écrite');

	}

	/** Une ouverture validée, avec ou sans extourne : le fichier sans à-nouveaux s'importe. */
	public function testValidatedExit(): void {

		$eFinancialYear = $this->createOpened();

		$this->checkValidatedExit($eFinancialYear);

	}

	public function testValidatedExitWithReversal(): void {

		$eFinancialYear = $this->createOpenedWithReversal();

		$gaps = $this->checkValidatedExit($eFinancialYear);

		$this->assertEquals(-50.0, $gaps['kept'][61600000]['opening'] ?? NULL, 'l\'extourne est dans l\'écart, aucun à-nouveau ne la reprendrait : '.json_encode($gaps['kept']));

	}

	private function checkValidatedExit(FinancialYear $eFinancialYear): array {

		\journal\OperationLib::lockUntilDate($eFinancialYear, '2022-01-01', NULL);

		$opening = $this->getBalances($eFinancialYear, '2022-01-01');
		$gaps = $this->read(self::LINES_2022, '2022')['content.opening']['items'][0][1] ?? [];

		$this->assertEquals(['kept', 'validated'], [$gaps['refusal'] ?? NULL, $gaps['keptBy'] ?? NULL], 'le fichier et ses à-nouveaux sont refusés');

		// L'ouverture n'a au 108 que le résultat affecté
		$problems = $this->read($this->getTransferLines([['2', '20220101', '12000000', '10120000', -$opening['108']]]), '2022');

		$this->assertEquals('repeated', $problems['content.opening']['items'][0][1]['refusal'] ?? NULL, 'sans eux mais avec l\'affectation du 12, aussi');
		$this->assertFalse(str_contains(new ImportUi()->getProblems('fichier.txt', $problems), 'contient aussi'), 'et le refus ne demande pas des à-nouveaux qui seraient refusés');

		$this->launch('2022', NULL, $this->deposit($this->getTransferLines([]), '2022'));

		$this->assertEquals($opening, $this->getBalances($eFinancialYear, '2022-01-01'), 'l\'ouverture validée reste');
		$this->assertEquals(round($opening['512'] + 200, 2), $this->getBalances($eFinancialYear, '2022-12-31')['512'], 'et la vente du fichier est écrite');

		return $gaps;

	}

	/** Une ouverture saisie se supprime, et le fichier passe ; validée, elle ne se supprime plus et le refus le dit. */
	public function testWritten(): void {

		$eFinancialYear = $this->createFinancialYear('2022');
		$hash = $this->write($eFinancialYear, 70.0);

		$this->assertEquals('written', $this->read(self::LINES_2022, '2022')['content.opening']['items'][0][1]['keptBy'] ?? NULL, 'l\'ouverture est saisie');

		\journal\OperationLib::lockUntilDate($eFinancialYear, '2022-01-01', NULL);

		$problems = $this->read(self::LINES_2022, '2022');

		$this->assertEquals('validated', $problems['content.opening']['items'][0][1]['keptBy'] ?? NULL, 'saisie puis validée, elle est validée');
		$this->assertFalse(str_contains(new ImportUi()->getProblems('fichier.txt', $problems), 'Supprimez'), 'le refus ne demande pas de la supprimer');

		\journal\Operation::model()->whereHash($hash)->update(['number' => NULL, 'validatedAt' => NULL]);
		$this->deleteWritten($hash);

		$this->launch('2022', NULL, $this->deposit(self::LINES_2022, '2022'));

		$this->assertEquals(self::EXPECTED, $this->getBalances($eFinancialYear, '2022-01-01'), 'supprimée, elle laisse la place à celle du fichier');

	}

	/** Un à-nouveau saisi à côté de l'ouverture calculée survivrait à « Remplacer » : refus, puis le fichier passe une fois la ligne supprimée. */
	public function testRemaining(): void {

		$eFinancialYear = $this->createOpened();
		$hash = $this->write($eFinancialYear, 70.0);

		$problems = $this->read(self::LINES_2022, '2022');
		$gaps = $problems['content.opening']['items'][0][1] ?? [];

		$this->assertEquals(['remaining', 'written', []], [$gaps['refusal'] ?? NULL, $gaps['keptBy'] ?? NULL, $gaps['actions'] ?? NULL], '« Remplacer » n\'est pas proposé');
		$this->assertEquals([['10100000', -70.0], ['51200000', 70.0]], $this->sortLines($gaps['remaining'] ?? []), 'les comptes et les montants saisis');

		$html = new ImportUi()->getProblems('fichier.txt', $problems);

		$this->assertTrue(str_contains($html, '51200000') and str_contains($html, 'Supprimez'), 'le refus nomme les comptes et le geste');

		$this->command(self::LINES_2022, '2022', Import::REPLACE);

		$this->assertTrue(str_contains(implode("\n", $this->output), '51200000 70,00'), 'la ligne de commande aussi : '.implode(' / ', $this->output));

		\journal\OperationLib::lockUntilDate($eFinancialYear, '2022-01-01', NULL);
		$this->assertEquals(['kept', 'validated'], array_values(array_intersect_key($this->read(self::LINES_2022, '2022')['content.opening']['items'][0][1] ?? [], ['refusal' => 1, 'keptBy' => 1])), 'validés, ils ne se suppriment plus');
		\journal\Operation::model()->whereFinancialYear($eFinancialYear)->update(['number' => NULL, 'validatedAt' => NULL]);

		$this->deleteWritten($hash);

		$this->launch('2022', Import::REPLACE, $this->deposit(self::LINES_2022, '2022'));

		$this->assertEquals(self::EXPECTED, $this->getBalances($eFinancialYear, '2022-01-01'), 'l\'ouverture est celle du fichier, au centime');

	}

	/** La ligne saisie entre la réponse et la file : l'import revient dans le parcours sans rien écrire. */
	public function testRemainingMeanwhile(): void {

		$eFinancialYear = $this->createOpened();

		$eImport = $this->deposit(self::LINES_2022, '2022');

		$this->prepare('2022', Import::REPLACE);
		$this->write($eFinancialYear, 0.01);

		$this->assertFalse(ImportLib::treatImport($this->eStructure, ImportLib::getById($eImport['id'])), 'l\'import n\'est pas écrit');
		$this->assertEquals('remaining', ImportLib::getLot()[$eImport['id']]['openingGaps']['refusal'], 'et le lot dit pourquoi, au centime');

	}

	/** Des à-nouveaux venus d'un FEC : cet import retiré, l'autre fichier s'importe. */
	public function testImportedExit(): void {

		$eFinancialYear = $this->createFinancialYear('2022');

		$lines = self::LINES_2022;
		$lines[0][5] = 11600.0;
		$lines[2][6] = 10100.0;

		$eImport = $this->launch('2022', NULL, $this->deposit($lines, '2022'));

		$this->assertEquals('imported', $this->read(self::LINES_2022, '2022')['content.opening']['items'][0][1]['keptBy'] ?? NULL, 'les à-nouveaux viennent d\'un FEC');

		$fw = new \FailWatch();
		ImportLib::withdraw(ImportLib::getById($eImport['id']), ImportLib::getOperations($eImport));

		$this->assertTrue($fw->ok(), 'l\'import se retire : '.json_encode($fw->get()));

		$this->launch('2022', NULL, $this->deposit(self::LINES_2022, '2022'));

		$this->assertEquals(self::EXPECTED, $this->getBalances($eFinancialYear, '2022-01-01'), 'les à-nouveaux sont ceux du second fichier');

	}

	/** Assujettie, la TVA due à la clôture est dans l'ouverture et dans le fichier : elle n'est ni un écart ni comptée deux fois. */
	public function testWithVat(): void {
		$this->checkVat(TRUE);
	}

	public function testWithoutVat(): void {
		$this->checkVat(FALSE);
	}

	private function setVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		$this->eStructure->conf()['hasVat'] = $hasVat;
		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

	private function checkVat(bool $hasVat): void {

		$this->setVat($hasVat);

		$vat = $hasVat ? 220.0 : 0.0;

		$lines2021 = self::LINES_2021;
		$lines2021[4][5] += $vat;
		$lines2022 = self::LINES_2022;
		$lines2022[0][5] += $vat;

		if($hasVat) {
			$lines2021[] = ['VEN', 'Ventes', '3', '20210601', '44571000', 0.0, $vat];
			$lines2022[] = ['ODB', 'OD Bilan', '1', '20220101', '44571000', 0.0, $vat];
		}

		$eFinancialYear = $this->createOpened($lines2021);

		$this->assertEquals($hasVat, $this->eStructure->conf()['hasVat'], 'le réglage est posé');
		$this->assertEquals(-$vat, $this->getBalances($eFinancialYear, '2022-01-01')['445'], 'la TVA de l\'ouverture');

		$this->assertEquals('repeated', ImportLib::getOpeningGaps($eFinancialYear, $this->getContent(array_values(array_filter($lines2022, fn(array $line) => $line[0] !== 'ODB'))))['refusal'], 'sans à-nouveaux, les virements sont répétés');

		$eImport = $this->deposit($lines2022, '2022');
		$gaps = ImportLib::getLot()[$eImport['id']]['openingGaps'];

		$this->assertEquals([[Import::REPLACE], ['10100000', '10800000']], [$gaps['actions'], array_map(strval(...), array_keys($gaps['closing']))], 'l\'écart tient aux capitaux propres');

		$this->launch('2022', Import::REPLACE, $eImport);

		$this->assertEquals(array_replace(self::EXPECTED, ['512' => 11500.0 + $vat, '445' => 0.0 - $vat]), $this->getBalances($eFinancialYear, '2022-01-01'), 'les soldes du cabinet');

	}

	/** Un virement qui dépasse le solde se signale sur l'écran et en ligne de commande, et le fichier s'importe. */
	public function testWithoutOpeningMoved(): void {

		$eFinancialYear = $this->createOpened();

		$eImport = $this->deposit($this->getTransferLines([['2', '20220630', '12000000', '10120000', 2000.0]]), '2022');

		$this->assertTrue(in_array('exercises', ImportLib::getLotContext($this->eStructure, [])['steps']), 'l\'étape Exercices montre la mention');

		$html = $this->getTunnel();

		$this->assertTrue(str_contains($html, '12000000') and str_contains($html, '30/06/2022'), 'avec le compte et la date');

		$this->launch('2022', NULL, $eImport);

		$this->assertEquals(2000.0, $this->getBalances($eFinancialYear, '2022-12-31')['12'], 'le virement est écrit');

	}

	public function testCommandMoved(): void {

		$this->createOpened();

		$eImport = $this->command($this->getTransferLines([['2', '20220630', '12000000', '10120000', 2000.0]]), '2022', NULL);

		$this->assertEquals(Import::DONE, $eImport['status'], 'le fichier s\'importe');
		$this->assertTrue(str_contains(implode("\n", $this->output), '2022-06-30 écriture 2 : 12000000 2 000,00, solde 0,00'), 'la mention est imprimée : '.implode(' / ', $this->output));

	}

	/** Le montant déjà viré au 108 : la ligne de commande importe le fichier et le dit. */
	public function testCommandOwner(): void {

		$this->createOpened();

		$eImport = $this->command($this->getTransferLines([['2', '20220101', '10820000', '10120000', 8500.0]]), '2022', NULL);
		$output = implode("\n", $this->output);

		$this->assertEquals(Import::DONE, $eImport['status'], 'le fichier s\'importe');
		$this->assertTrue(str_contains($output, '2022-01-01 écriture 2 : 10820000 8 500,00, solde -3 000,00') and str_contains($output, 'retirer l\'import'), 'la mention est imprimée : '.$output);

	}

	/** L'ouverture est validée entre la réponse et la file : rien n'est écrit et l'import revient dans le parcours. */
	public function testOpeningChangedMeanwhile(): void {

		$eFinancialYear = $this->createOpened();
		$opening = $this->getBalances($eFinancialYear, '2022-12-31');

		$eImport = $this->deposit(self::LINES_2022, '2022');

		$this->prepare('2022', Import::REPLACE);

		\journal\OperationLib::lockUntilDate($eFinancialYear, '2022-01-01', NULL);

		$this->assertFalse(ImportLib::treatImport($this->eStructure, ImportLib::getById($eImport['id'])), 'l\'import n\'est pas écrit');

		$eImport = ImportLib::getById($eImport['id']);

		$this->assertEquals([Import::FEEDBACK_REQUESTED, NULL], [$eImport['status'], $eImport['openingAction']], 'il redemande sa réponse');
		$this->assertEquals($opening, $this->getBalances($eFinancialYear, '2022-12-31'), 'aucune ligne n\'est écrite');

		$lot = ImportLib::getLotContext($this->eStructure, []);

		$this->assertEquals('kept', $lot['cImport'][$eImport['id']]['openingGaps']['refusal'], 'le lot dit le refus');
		$this->assertTrue(str_contains($this->getTunnel(), 'fec:doCancel'), 'et le fichier peut être retiré');

		$fw = new \FailWatch();
		ImportLib::buildLot($this->eStructure, ImportLib::getLot(), []);

		$this->assertTrue($fw->has('Import::opening.refused'), 'le lot ne se lance pas');

	}

	/** La mention du 108 donne le bouton qui retire le fichier : le parcours repart sans lui, avec l'autre fichier du lot. */
	public function testOwnerCancelled(): void {

		$this->createOpened();

		$eImport = $this->deposit($this->getTransferLines([['2', '20220101', '10820000', '10120000', 8500.0]]), '2022');
		$getButtons = fn() => preg_match_all('/fec:doCancel[^>]* post-id="(\d+)"/', $this->getTunnel(), $matches) > 0 ? array_map(intval(...), $matches[1]) : [];

		$this->assertEquals([$eImport['id']], $getButtons(), 'le bouton est sous la mention');

		// Un second virement du même montant : le premier, en attente, compte dans son calcul
		$lines = $this->getTransferLines([['5', '20220101', '10820000', '10120000', 8500.0]]);
		$eImportOther = $this->deposit($lines, '2022');
		$balance = $this->mentions[0]['balance'];

		$this->assertEquals([$eImport['id'], $eImportOther['id']], $getButtons(), 'un bouton par fichier');

		// Le geste du bouton
		$eImportCancelled = ImportLib::getById($eImport['id']);
		$fw = new \FailWatch();
		$eImportCancelled->build(['status'], ['status' => Import::CANCELLED]);
		ImportLib::update($eImportCancelled, ['status']);
		$this->assertTrue($fw->ok(), 'le fichier se retire');

		$this->assertEquals([$eImportOther['id']], array_values(ImportLib::getLot()->getIds()), 'le lot garde l\'autre fichier');

		$this->assertEquals([$eImportOther['id']], $getButtons(), 'le parcours repart avec l\'autre seul');
		$this->assertTrue(str_contains($this->getTunnel(), 'class="onboarding" data-step="2"'), 'à l\'étape Exercices');

		$owner = ImportLib::getLot()[$eImportOther['id']]['openingGaps']['owner'];
		$this->assertEquals([1, -8500.0], [count($owner), round($owner[0]['balance'] - $balance, 2)], 'le fichier retiré ne compte plus au solde du 108');

		// Le dernier fichier retiré, le parcours revient au dépôt
		$eImportOther = ImportLib::getById($eImportOther['id']);
		$eImportOther['status'] = Import::CANCELLED;
		ImportLib::update($eImportOther, ['status']);

		$this->assertTrue(str_contains($this->getTunnel(), 'class="onboarding" data-step="1"'), 'au dépôt');

	}

	/** La file a pris le fichier : ni bouton, ni phrase qui le demande. */
	public function testOwnerTaken(): void {

		$this->createOpened();

		$eImport = $this->deposit($this->getTransferLines([['2', '20220101', '10820000', '10120000', 8500.0]]), '2022');

		$eTask = new \queue\Task([
			'reference' => $this->eStructure['id'],
			'action' => ImportLib::TREAT,
			'element' => $eImport['id'],
			'payload' => [],
			'status' => \queue\Task::RUNNING,
			'tries' => 0,
			'runAt' => new \Sql('NOW()'),
			'createdAt' => new \Sql('NOW()'),
		]);

		\queue\Task::model()->insert($eTask);

		$tunnel = html_entity_decode($this->getTunnel(), ENT_QUOTES);

		$this->assertEquals([TRUE, FALSE, FALSE], [str_contains($tunnel, 'le montant déjà viré'), str_contains($tunnel, 'retirez ce fichier'), str_contains($tunnel, 'fec:doCancel')], 'la mention reste, sans le bouton');

	}

	/** Un import lancé avant l'ouverture, sans réponse sur les à-nouveaux : ils ne s'ajoutent pas à ceux de l'exercice. */
	public function testOpenedMeanwhile(): void {

		$eFinancialYear = $this->createFinancialYear('2021');
		$eFinancialYearNext = $this->createFinancialYear('2022');

		$this->launch('2021', NULL, $this->deposit(self::LINES_2021, '2021'));

		$eImport = $this->deposit(self::LINES_2022, '2022');

		$this->prepare('2022', NULL);
		$this->open($eFinancialYear, $eFinancialYearNext);

		$this->assertFalse(ImportLib::treatImport($this->eStructure, ImportLib::getById($eImport['id'])), 'l\'import n\'est pas écrit');
		$this->assertEquals(Import::FEEDBACK_REQUESTED, ImportLib::getById($eImport['id'])['status'], 'il pose sa question');
		$this->assertTrue(ImportLib::getLot()[$eImport['id']]['hasOpeningQuestion'], 'que le lot affiche');

	}

	/** Le second fichier de l'exercice se compare aux à-nouveaux du premier, qui remplacent l'ouverture. */
	public function testTwoFiles(): void {

		$this->createOpened();

		$this->deposit(self::LINES_2022, '2022');

		$other = array_map(fn(array $line) => array_replace($line, [3 => ($line[3] === '20221231') ? '20221130' : $line[3]]), array_merge(array_slice(self::LINES_2022, 0, 4), array_slice(self::LINES_2022, 8)));

		$this->assertEquals([], $this->read($other, '2022'), 'les mêmes à-nouveaux passent');

		$other[2][6] = 9000.0;
		$other[3][6] = 4000.0;

		$problems = $this->read($other, '2022');

		$this->assertEquals('file', $problems['content.opening']['items'][0][1]['keptBy'] ?? NULL, 'd\'autres à-nouveaux sont refusés : '.json_encode(array_keys($problems)));

	}

	/** Une perte, et l'amortissement ramené au poste de son immobilisation. */
	public function testLossAndAmortization(): void {

		$lines2021 = array_merge(self::LINES_2021, [
			['OD', 'OD', '5', '20210301', '21540000', 6000.0, 0.0],
			['OD', 'OD', '5', '20210301', '51200000', 0.0, 6000.0],
			['OD', 'OD', '6', '20211231', '68112000', 5000.0, 0.0],
			['OD', 'OD', '6', '20211231', '28154000', 0.0, 5000.0],
		]);

		$eFinancialYear = $this->createOpened($lines2021);

		$lines = [
			['ODB', 'OD Bilan', '1', '20220101', '51200000', 5500.0, 0.0],
			['ODB', 'OD Bilan', '1', '20220101', '21540000', 6000.0, 0.0],
			['ODB', 'OD Bilan', '1', '20220101', '28154000', 0.0, 5000.0],
			['ODB', 'OD Bilan', '1', '20220101', '10810000', 1500.0, 0.0],
			['ODB', 'OD Bilan', '1', '20220101', '10820000', 0.0, 10000.0],
			['ODB', 'OD Bilan', '1', '20220101', '12000000', 2000.0, 0.0],
		];

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($lines));

		$this->assertEquals([Import::REPLACE], $gaps['actions'], 'le bilan est le même : '.json_encode($gaps));

		// L'amortissement manque et la valeur nette baisse d'autant : même poste, même montant
		$lines[1][5] = 1000.0;
		unset($lines[2]);

		$this->assertEquals([Import::REPLACE], ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($lines))['actions'], 'la valeur nette du poste est la même');

	}

	/** Le plan des associations n'a pas de modèle de bilan : la comparaison se fait par comptes. */
	public function testAssociationPlan(): void {

		$eFinancialYear = $this->createOpened();
		$eFinancialYear['plan'] = FinancialYear::ASSOCIATION;

		$this->assertEquals([Import::REPLACE], ImportLib::getOpeningGaps($eFinancialYear, $this->getContent(self::LINES_2022))['actions'], 'l\'écart reste dans les comptes 10 à 14');

		// Le cabinet reprend le résultat directement au report à nouveau, d'une racine à l'autre
		$lines = self::LINES_2022;
		$lines[3][4] = '11000000';

		$this->assertEquals([Import::REPLACE], ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($lines))['actions'], 'le 11 et le 12 sont des capitaux propres');

		$lines = self::LINES_2022;
		$lines[0][5] = 11600.0;
		$lines[2][6] = 10100.0;

		$this->assertEquals('closing', ImportLib::getOpeningGaps($eFinancialYear, $this->getContent($lines))['refusal'], 'un écart de banque est refusé');

	}

	/**
	 * À l'engagement, l'extourne posée par l'ouverture compte dans l'écart : un fichier qui passe la sienne l'ajouterait à
	 * celle-ci. Sans elle, le même fichier garde ses deux choix (testSkipCompany).
	 */
	public function testAccrualReversal(): void {

		$eFinancialYear = $this->createOpenedWithReversal();

		$gaps = ImportLib::getOpeningGaps($eFinancialYear, $this->getContent([
			['ODB', 'OD Bilan', '1', '20220101', '51200000', 11500.0, 0.0],
			['ODB', 'OD Bilan', '1', '20220101', '40810000', 0.0, 50.0],
			['ODB', 'OD Bilan', '1', '20220101', '10100000', 0.0, 8500.0],
			['ODB', 'OD Bilan', '1', '20220101', '12000000', 0.0, 2950.0],
		]));

		$this->assertEquals([Import::REPLACE], $gaps['actions'], 'l\'extourne ne se garde pas');
		$this->assertEquals([], $gaps['closing'], 'les à-nouveaux du fichier sont ceux de la clôture : '.json_encode($gaps['closing']));
		$this->assertEquals([-50.0, -50.0], [$gaps['kept'][40800000]['gap'] ?? NULL, $gaps['kept'][61600000]['opening'] ?? NULL], 'ses deux comptes sont dans l\'écart : '.json_encode($gaps['kept']));

	}

	/**
	 * En société, l'ouverture laisse le résultat au 12 jusqu'à l'assemblée : l'affectation du cabinet, au 30 juin, ne se
	 * double pas quand les à-nouveaux identiques du fichier sont écartés.
	 */
	public function testSkipCompany(): void {

		$eFinancialYearPrevious = $this->createFinancialYear('2021', 5710);
		$eFinancialYear = $this->createFinancialYear('2022', 5710);

		$this->launch('2021', NULL, $this->deposit(array_map(fn(array $line) => array_replace($line, [4 => str_starts_with($line[4], '108') ? '10130000' : $line[4]]), self::LINES_2021), '2021'));
		$this->open($eFinancialYearPrevious, $eFinancialYear);

		$lines = [
			['ODB', 'OD Bilan', '1', '20220101', '51200000', 11500.0, 0.0],
			['ODB', 'OD Bilan', '1', '20220101', '10130000', 0.0, 8500.0],
			['ODB', 'OD Bilan', '1', '20220101', '12000000', 0.0, 3000.0],
			['OD', 'OD', '2', '20220630', '12000000', 3000.0, 0.0],
			['OD', 'OD', '2', '20220630', '11000000', 0.0, 3000.0],
		];

		$eImport = $this->deposit($lines, '2022');

		$this->assertEquals([[Import::REPLACE, Import::SKIP], []], [ImportLib::getLot()[$eImport['id']]['openingGaps']['actions'], ImportLib::getLot()[$eImport['id']]['openingGaps']['kept']], 'aucun écart, les deux choix restent');

		$this->launch('2022', Import::SKIP, $eImport);

		$this->assertEquals(['101' => -8500.0, '108' => 0.0, '12' => -3000.0, '445' => 0.0, '512' => 11500.0], $this->getBalances($eFinancialYear, '2022-01-01'), 'au soir du 01/01/2022');
		$this->assertEquals(['101' => -8500.0, '108' => 0.0, '12' => 0.0, '445' => 0.0, '512' => 11500.0], $this->getBalances($eFinancialYear, '2022-12-31'), 'après l\'affectation du 30/06/2022');

		// L'assemblée du 30 juin saisie dans Ouvretaferme : le fichier qui l'écrit aussi solderait le 12 deux fois
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ALLOCATION.\journal\JournalSetting::HASH_LETTER_RETAINED);

		foreach([['12000000', \journal\Operation::DEBIT], ['11000000', \journal\Operation::CREDIT]] as [$accountLabel, $type]) {

			// Insertion directe : seule l'affectation du résultat écrit un hash en `rn`, que OperationLib::create() refuse
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'accountNumber' => $accountLabel,
				'accountLabel' => $accountLabel,
				'date' => '2022-06-30',
				'occurredAt' => '2022-06-30',
				'description' => 'zzRepriseOpeningGap affectation',
				'amount' => 3000.0,
				'type' => $type,
				'hash' => $hash,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

		$this->assertEquals([Import::REPLACE], ImportLib::getOpeningGaps(FinancialYearLib::getById($eFinancialYear['id']), $this->getContent($lines))['actions'], 'l\'affectation de l\'assemblée compte dans l\'écart');

	}

	/** Le modèle de bilan range déjà le 101 et le 108 d'une entreprise individuelle au même poste. */
	public function testPosts(): void {

		foreach(['10120000', '10800000', '10820000'] as $class) {
			foreach([-100.0, 100.0] as $amount) {
				$this->assertEquals(['liabilities', 'capital'], \overview\BalanceSheetModelLib::getPostByAccount(\overview\BalanceSheetModelLib::AGRICULTURAL, $class, \overview\BalanceSheetModelLib::LIABILITIES, TRUE, $amount), $class.' '.$amount);
			}
		}

		$this->assertEquals(['liabilities', 'result'], \overview\BalanceSheetModelLib::getPostByAccount(\overview\BalanceSheetModelLib::AGRICULTURAL, '12000000', \overview\BalanceSheetModelLib::LIABILITIES, TRUE, 100.0), 'le 12 a son poste');

	}

	/** 2021 importé et clos, 2022 ouvert par Ouvretaferme. */
	private function createOpened(array $lines2021 = self::LINES_2021, string $accountingType = FinancialYear::CASH, array $journalCodes = []): FinancialYear {

		$eFinancialYearPrevious = $this->createFinancialYear('2021', accountingType: $accountingType);
		$eFinancialYear = $this->createFinancialYear('2022', accountingType: $accountingType);

		$this->launch('2021', NULL, $this->deposit($lines2021, '2021'));
		$this->open($eFinancialYearPrevious, $eFinancialYear, $journalCodes);

		if($lines2021 === self::LINES_2021) {

			// La clôture a viré le 108 au 101, l'ouverture affecte le résultat au 108
			$this->assertEquals(['101' => -8500.0, '108' => 0.0, '12' => 0.0, '445' => 0.0, '512' => 11500.0], $this->getBalances($eFinancialYearPrevious, '2021-12-31'), 'la clôture solde le 108');
			$this->assertEquals(['101' => -8500.0, '108' => -3000.0, '12' => 0.0, '445' => 0.0, '512' => 11500.0], $this->getBalances($eFinancialYear, '2022-01-01'), 'l\'ouverture affecte le résultat');

		}

		return FinancialYearLib::getById($eFinancialYear['id']);

	}

	/** Une charge à payer de 50 € au 31/12/2021, dans un journal extournable, contre-passée par l'ouverture de 2022. */
	private function createOpenedWithReversal(): FinancialYear {

		$fw = new \FailWatch();

		$eJournalCode = new \journal\JournalCode();
		$eJournalCode->build(\journal\JournalCodeLib::getPropertiesCreate(), ['code' => 'ZEX', 'name' => 'zzRepriseOpeningGap', 'isReversable' => TRUE]);

		$fw->validate();

		\journal\JournalCodeLib::create($eJournalCode);

		$eFinancialYear = $this->createOpened([...self::LINES_2021,
			['ZEX', 'zzRepriseOpeningGap', '5', '20211231', '61600000', 50.0, 0.0],
			['ZEX', 'zzRepriseOpeningGap', '5', '20211231', '40810000', 0.0, 50.0],
		], FinancialYear::ACCRUAL, [(string)$eJournalCode['id']]);

		$this->assertEquals(1, \journal\Operation::model()->whereFinancialYear($eFinancialYear)->whereAccountLabel('61600000')->whereType(\journal\Operation::CREDIT)->whereAmount(50.0)->count(), 'l\'ouverture a écrit l\'extourne');

		return $eFinancialYear;

	}

	/** Une ligne d'à-nouveau que l'utilisateur saisit au journal de bilan, avec sa contrepartie au capital. */
	private function write(FinancialYear $eFinancialYear, float $amount): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([['51200000', \journal\Operation::DEBIT], ['10100000', \journal\Operation::CREDIT]] as [$accountLabel, $type]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN),
				'accountNumber' => $accountLabel,
				'accountLabel' => $accountLabel,
				'date' => $eFinancialYear['startDate'],
				'occurredAt' => $eFinancialYear['startDate'],
				'description' => 'zzRepriseOpeningGap saisie',
				'amount' => $amount,
				'type' => $type,
				'hash' => $hash,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

		return $hash;

	}

	/** Des lignes insérées sans passer par OperationLib::create(), qui refuse les lettres de l'ouverture. */
	private function insertLines(FinancialYear $eFinancialYear, string $letter, array $lines): void {

		$hash = \journal\OperationLib::generateHash($letter);

		foreach($lines as [, , , $date, $accountLabel, $debit, $credit]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'accountNumber' => $accountLabel,
				'accountLabel' => $accountLabel,
				'date' => date('Y-m-d', strtotime($date)),
				'occurredAt' => date('Y-m-d', strtotime($date)),
				'description' => 'zzRepriseOpeningGap',
				'amount' => $debit + $credit,
				'type' => ($debit > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
				'hash' => $hash,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

	private function deleteWritten(string $hash): void {

		$fw = new \FailWatch();
		\journal\OperationLib::deleteByHash($hash);

		$this->assertTrue($fw->ok(), 'l\'écriture saisie se supprime : '.json_encode($fw->get()));
		$this->assertEquals(0, \journal\Operation::model()->whereHash($hash)->count(), 'il n\'en reste rien');

	}

	private function sortLines(array $lines): array {

		$lines = array_map(fn(array $line) => [$line['account'], $line['amount']], $lines);
		sort($lines);

		return $lines;

	}

	/** Un fichier sans à-nouveaux : les virements donnés [numéro, date, débit, crédit, montant], puis une vente. */
	private function getTransferLines(array $transfers): array {

		$lines = [];

		foreach($transfers as [$number, $date, $debit, $credit, $amount]) {
			$lines[] = ['OD', 'OD', $number, $date, $debit, $amount, 0.0];
			$lines[] = ['OD', 'OD', $number, $date, $credit, 0.0, $amount];
		}

		return [...$lines, ...array_slice(self::LINES_2022, 8)];

	}

	private function open(FinancialYear $eFinancialYearPrevious, FinancialYear $eFinancialYear, array $journalCodes = []): void {

		$eFinancialYearPrevious = FinancialYearLib::getById($eFinancialYearPrevious['id']);
		$this->eStructure['eFinancialYear'] = $eFinancialYearPrevious;

		$fw = new \FailWatch();
		$this->assertTrue(ClosingLib::closeFinancialYear($this->eStructure, $eFinancialYearPrevious), '2021 se clôt '.json_encode($fw->get()));

		FinancialYearLib::openFinancialYear(FinancialYearLib::getById($eFinancialYear['id']), $journalCodes);

	}

	private function getContent(array $lines): string {

		$money = fn(float $value) => number_format($value, 2, ',', '');

		$content = self::HEADER;

		foreach($lines as $line) {

			[$journal, $journalLabel, $number, $date, $account, $debit, $credit] = $line;

			// L'auxiliaire, quand la ligne en a un
			$ancillary = $line[7] ?? '';

			$content .= "\n".implode('|', [$journal, $journalLabel, $number, $date, $account, 'Compte '.$account, $ancillary, $ancillary, 'P'.$number, $date, 'zzRepriseOpeningGap', $money($debit), $money($credit), '', '', '', '', '']);

		}

		return $content;

	}

	private function getTunnel(): string {

		// Ce que fec:import ajoute avant l'écran
		$this->eStructure['hasInvoicingIn'] = FALSE;

		return new ImportUi()->getTunnel($this->eStructure, ImportLib::getLotContext($this->eStructure, []), [], FALSE, FALSE);

	}

	private function read(array $lines, string $year, Import $eImport = new Import()): array {
		return ImportLib::read($this->eStructure, $eImport, 'zzRepriseOpeningGap'.$year.'.txt', $this->getContent($lines));
	}

	private function deposit(array $lines, string $year): Import {

		$eImport = new Import(['createdBy' => $this->eUser]);
		$problems = $this->read($lines, $year, $eImport);

		$this->assertEquals([], $problems, 'le fichier de '.$year.' est accepté : '.json_encode($problems));

		ImportLib::create($eImport);

		$gaps = ImportLib::getLot()[$eImport['id']]['openingGaps'] ?? NULL;
		$this->mentions = ($gaps === NULL) ? [] : [...$gaps['owner'], ...$gaps['moved']];
		$this->shared = $gaps['shared'] ?? [];

		return $eImport;

	}

	private function prepare(string $year, ?string $action): void {

		$cImport = ImportLib::getLot();

		$fw = new \FailWatch();
		$built = ImportLib::buildLot($this->eStructure, $cImport, [
			'financialYearStatus' => [$year.'-01-01' => Import::OPEN],
		] + (($action === NULL) ? [] : ['openingAction' => [$year.'-01-01' => $action]]));

		$this->assertTrue($fw->ok(), 'le lot de '.$year.' a ses réponses : '.json_encode($fw->get()));

		ImportLib::importLot($cImport, $built['cJournalCode'], $built['cFinancialYear'], $built['cConfiguration'], $built['steps'], $built['bankAccounts']);

	}

	private function launch(string $year, ?string $action, Import $eImport): Import {

		$this->prepare($year, $action);

		ImportLib::treatImport($this->eStructure, ImportLib::getById($eImport['id']));

		$eImport = ImportLib::getById($eImport['id']);

		$this->assertEquals(Import::DONE, $eImport['status'], 'l\'import de '.$year.' est écrit');

		return $eImport;

	}

	private function command(array $lines, string $year, ?string $action): Import {

		$this->path = tempnam(sys_get_temp_dir(), 'zzRepriseOpeningGap');
		file_put_contents($this->path, $this->getContent($lines));

		$this->output = [];

		try {

			RepriseLib::import($this->eStructure, array_filter([
				'fec' => $this->path,
				'year' => $year,
				'status' => 'open',
				'user' => $this->eUser['id'],
				'opening' => $action,
			]), TRUE, function(string $line) {
				$this->output[] = $line;
			});

		} finally {
			unlink($this->path);
		}

		return Import::model()
			->select(Import::getSelection())
			->sort(['id' => SORT_DESC])
			->get();

	}

	private function createFinancialYear(string $year, int $legalCategory = \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, string $accountingType = FinancialYear::CASH): FinancialYear {

		// Sans build() : il refuserait un exercice qui ne touche pas ceux de la structure de référence (2023 manque)
		$eFinancialYear = new FinancialYear([
			'startDate' => $year.'-01-01',
			'endDate' => $year.'-12-31',
			'status' => FinancialYear::OPEN,
			'accountingType' => $accountingType,
			'accountingMode' => FinancialYear::ACCOUNTING,
			'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE,
			'incomeTax' => FinancialYear::IR,
			'plan' => FinancialYear::AGRICULTURAL,
			'legalCategory' => $legalCategory,
			'associates' => 1,
		]);

		FinancialYearLib::create($eFinancialYear);

		return FinancialYearLib::getById($eFinancialYear['id']);

	}

	private function sumAccount(FinancialYear $eFinancialYear, string $prefix): float {

		$cOperation = \journal\Operation::model()
			->select(['type', 'amount'])
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel('LIKE', $prefix.'%')
			->getCollection();

		return round($cOperation->sum(fn(\journal\Operation $eOperation) => ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount']), 2);

	}

	/** Débit moins crédit par racine, jusqu'à la date comprise. */
	private function getBalances(FinancialYear $eFinancialYear, string $date): array {

		$balances = array_fill_keys(['101', '108', '12', '445', '512'], 0.0);

		$cOperation = \journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereFinancialYear($eFinancialYear)
			->whereDate('<=', $date)
			->getCollection();

		foreach($cOperation as $eOperation) {
			foreach($balances as $prefix => $balance) {
				if(str_starts_with($eOperation['accountLabel'], (string)$prefix)) {
					$balances[$prefix] = round($balance + ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * $eOperation['amount'], 2);
				}
			}
		}

		return $balances;

	}

}
?>
