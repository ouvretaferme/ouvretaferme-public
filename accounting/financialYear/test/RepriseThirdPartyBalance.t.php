<?php
namespace financialYear;

/**
 * Les tiers que la reprise donne d'après un libellé de cabinet (step=tiers) à des règlements sans facture :
 * `RepriseLib::stripSettlementThirdParties()` les retire d'un compte où le bilan porte des tiers de sens
 * contraire, dans tous les exercices, et garde le nom de tout tiers qui a une facture ou un avoir.
 *
 * Chaque cas a son compte, que le décor F1 ne porte pas. Les exercices vont de 2094 à 2099, et la transaction
 * les retire avec leurs écritures et leurs tiers :
 * - 2094, repris d'un FEC qui donne un compte auxiliaire ;
 * - 2095 et 2096, repris d'un FEC sans compte auxiliaire ;
 * - 2097, clos sans import ;
 * - 2098, dernier exercice repris ;
 * - 2099, ouvert.
 *
 * Lancement : dev/test package=financialYear file=RepriseThirdPartyBalance
 */
class RepriseThirdPartyBalanceTest extends \account\AccountingTest {

	const FEC = \journal\JournalSetting::HASH_LETTER_FEC_IMPORT;
	const RETAINED = \journal\JournalSetting::HASH_LETTER_RETAINED;
	const MANUAL = 'm';

	const HEADER = "JournalCode\tJournalLib\tEcritureNum\tEcritureDate\tCompteNum\tCompteLib\tCompAuxNum\tCompAuxLib\tPieceRef\tPieceDate\tEcritureLib\tDebit\tCredit\tEcritureLet\tDateLet\tValidDate\tMontantdevise\tIdevise";

	private \Collection $cFinancialYear;

	/** @var array<string, \thirdParty\ThirdParty> */
	private array $thirdParties = [];

	private int $entry = 0;

	private function stage(string $accountingType): void {

		$this->cFinancialYear = new \Collection();
		$this->thirdParties = [];

		foreach([2094 => '41100000	C001', 2095 => '41100000	', 2096 => '41100000	', 2097 => NULL, 2098 => '41100000	', 2099 => NULL] as $year => $content) {

			// Sans build() ni FinancialYearLib::create() : build() refuserait un exercice de plus à côté de ceux
			// du décor, et l'exercice ne sert qu'à porter des écritures.
			$eFinancialYear = new FinancialYear([
				'startDate' => $year.'-01-01',
				'endDate' => $year.'-12-31',
				'status' => $year === 2099 ? FinancialYear::OPEN : FinancialYear::CLOSE,
				'accountingType' => $accountingType,
				'taxSystem' => FinancialYear::MICRO_BA,
				'legalCategory' => 1000,
				'accountingMode' => FinancialYear::ACCOUNTING,
				'associates' => 1,
			]);

			FinancialYear::model()->insert($eFinancialYear);

			$this->cFinancialYear[$year] = $eFinancialYear;

			if($content === NULL) {
				continue;
			}

			[$accountLabel, $code] = explode("\t", $content);

			// Sans ImportLib::create() : l'import n'a qu'à dire que l'exercice vient d'un FEC, et si celui-ci donne
			// un compte auxiliaire.
			$eImport = new Import([
				'financialYear' => $eFinancialYear,
				'financialYearStatus' => $eFinancialYear['status'] === FinancialYear::CLOSE ? Import::CLOSED : Import::OPEN,
				'filename' => '999999999FEC'.$year.'1231.txt',
				'status' => Import::DONE,
				'content' => self::HEADER."\r\n".implode("\t", ['VE', 'Ventes', '1', $year.'0301', $accountLabel, 'Clients', $code, 'Client', 'F-1', $year.'0301', 'Vente', '1,00', '0,00', '', '', '', '', ''])."\r\n",
				'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
			]);

			Import::model()->insert($eImport);

		}

	}

	private function getThirdParty(string $name): \thirdParty\ThirdParty {

		return $this->thirdParties[$name] ??= \thirdParty\ThirdPartyLib::getOrCreateByName('Reprise 2094 '.$name);

	}

	/**
	 * Une écriture : la ligne du compte de tiers, au montant débit moins crédit, et sa contrepartie, un compte ou
	 * [compte => montant].
	 */
	private function entry(int $year, string $accountLabel, ?string $name, float $amount, string|array $counterpart, string $letter = self::FEC, bool $isOpening = FALSE, ?int $number = NULL): void {

		$hash = str_pad((string)++$this->entry, 19, 'z', STR_PAD_LEFT).$letter;
		$date = $year.($isOpening ? '-01-01' : '-03-01');

		$lines = [[$accountLabel, $name === NULL ? new \thirdParty\ThirdParty() : $this->getThirdParty($name), $amount]];

		foreach(is_array($counterpart) ? $counterpart : [$counterpart => -$amount] as $label => $value) {
			$lines[] = [(string)$label, new \thirdParty\ThirdParty(), $value];
		}

		foreach($lines as [$label, $eThirdParty, $value]) {

			// Sans OperationLib::create() : acceptWrite() refuse d'écrire dans un exercice clos, comme un à-nouveau.
			$eOperation = new \journal\Operation([
				'financialYear' => $this->cFinancialYear[$year],
				'accountLabel' => $label,
				'thirdParty' => $eThirdParty,
				'date' => $date,
				'occurredAt' => $date,
				'description' => 'Reprise '.$year,
				'type' => $value > 0.0 ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
				'amount' => abs($value),
				'hash' => $hash,
				'isOpening' => $isOpening,
				'number' => $number,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

	/** Les lignes du compte, dans l'ordre où le cas les a posées : « exercice tiers », « - » sans tiers. */
	private function getLines(string $accountLabel): array {

		$years = array_flip($this->cFinancialYear->makeArray(fn($eFinancialYear) => $eFinancialYear['id'], preserveKeys: TRUE));
		$names = array_flip(array_map(fn($eThirdParty) => $eThirdParty['id'], $this->thirdParties));

		return array_values(\journal\Operation::model()
			->select(['id', 'financialYear', 'thirdParty'])
			->whereAccountLabel($accountLabel)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn($eOperation) => $years[$eOperation['financialYear']['id']].' '.($eOperation['thirdParty']->empty() ? '-' : $names[$eOperation['thirdParty']['id']])));

	}

	/** [exercice => [écriture => tiers qu'elle portait]] des traces de retrait des exercices du test. */
	private function getTraces(): array {

		$years = array_flip($this->cFinancialYear->makeArray(fn($eFinancialYear) => $eFinancialYear['id'], preserveKeys: TRUE));
		$traces = [];

		foreach(\securing\Log::model()
			->select(['id', 'data'])
			->whereEvent(\securing\LogSetting::EVENT_FINANCIAL_YEAR_IMPORT_THIRD_PARTY)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eLog) {

			$year = $years[$eLog['data']['financialYear']['id']] ?? NULL;

			if($year !== NULL) {
				$this->assertFalse(isset($traces[$year]), 'un exercice n\'a qu\'une trace ('.$year.')');
				$traces[$year] = array_column($eLog['data']['operations'], 'thirdParty', 'id');
				ksort($traces[$year]);
			}

		}

		ksort($traces);

		return $traces;

	}

	/** [exercice => [écriture => tiers]] des écritures des comptes du test qui portent un tiers. */
	private function getNamed(): array {

		$years = array_flip($this->cFinancialYear->makeArray(fn($eFinancialYear) => $eFinancialYear['id'], preserveKeys: TRUE));
		$named = [];

		foreach(\journal\Operation::model()
			->select(['id', 'financialYear', 'thirdParty'])
			->whereFinancialYear('IN', $this->cFinancialYear)
			->whereThirdParty('!=', NULL)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eOperation) {
			$named[$years[$eOperation['financialYear']['id']]][$eOperation['id']] = $eOperation['thirdParty']['id'];
		}

		return $named;

	}

	/** Les règlements à trancher et le compte rendu de l'étape, bornés aux comptes du test. */
	private function strip(array $advances = []): array {

		$lines = [];

		$cFinancialYear = FinancialYear::model()
			->select(FinancialYear::getSelection())
			->sort(['startDate' => SORT_ASC])
			->getCollection(index: 'id');

		$unresolved = RepriseLib::stripSettlementThirdParties($cFinancialYear, function(string $line) use(&$lines) {
			$lines[] = $line;
		}, $advances);

		return [
			array_values(array_filter($unresolved, fn($detail) => preg_match('/^4[01]198/', $detail[0]) === 1)),
			array_values(array_filter($lines, fn($line) => preg_match('/compte 4[01]198/', $line) === 1)),
		];

	}

	public function testAccrual(): void {
		$this->play(FinancialYear::ACCRUAL);
	}

	public function testCash(): void {
		$this->play(FinancialYear::CASH);
	}

	private function play(string $accountingType): void {

		$this->stage($accountingType);

		// [compte => [cas, lignes attendues après l'étape]]
		$expected = [];

		// Une facture d'AMAP sous un nom, ses règlements sous deux autres, et l'à-nouveau de l'un dans l'exercice ouvert
		$this->entry(2095, '41198001', 'X', 100.0, '70100000');
		$this->entry(2095, '41198001', 'Y', -60.0, '51200000');
		$this->entry(2095, '41198001', 'Z', -40.0, '51200000');
		$this->entry(2099, '41198001', 'Y', -60.0, '10900000', self::RETAINED, TRUE);
		$expected['41198001'] = ['la facture garde son nom, les règlements le perdent dans tous les exercices', ['2095 X', '2095 -', '2095 -', '2099 -']];

		// Les règlements l'année qui suit la facture
		$this->entry(2095, '41198002', 'X', 100.0, '70100000');
		$this->entry(2096, '41198002', 'X', 100.0, '10900000', self::RETAINED, TRUE);
		$this->entry(2096, '41198002', 'Y', -60.0, '51200000');
		$this->entry(2096, '41198002', 'Z', -40.0, '51200000');
		$expected['41198002'] = ['la facture d\'un exercice et les règlements du suivant se jugent ensemble', ['2095 X', '2096 X', '2096 -', '2096 -']];

		// L'avoir d'un fournisseur face à la dette d'un autre
		$this->entry(2095, '40198003', 'X', -80.0, '60100000');
		$this->entry(2095, '40198003', 'Y', 30.0, '60100000');
		$expected['40198003'] = ['un avoir garde son tiers face à la dette d\'un autre', ['2095 X', '2095 Y']];

		// Un acompte à un fournisseur, facturé l'année suivante
		$this->entry(2095, '40198004', 'X', -70.0, '60100000');
		$this->entry(2095, '40198004', 'Y', 50.0, '51200000');
		$this->entry(2096, '40198004', 'X', -70.0, '10900000', self::RETAINED, TRUE);
		$this->entry(2096, '40198004', 'Y', 50.0, '10900000', self::RETAINED, TRUE);
		$this->entry(2096, '40198004', 'Y', -50.0, '60100000');
		$expected['40198004'] = ['un acompte facturé l\'année suivante garde son tiers les deux années', ['2095 X', '2095 Y', '2096 X', '2096 Y', '2096 Y']];

		// Un règlement seul dans le dernier exercice repris
		$this->entry(2098, '41198005', 'X', 100.0, '70100000');
		$this->entry(2098, '41198005', 'Y', -90.0, '51200000');
		$expected['41198005'] = ['un règlement du dernier exercice repris ne change pas', ['2098 X', '2098 Y']];

		// Un FEC qui donne un compte auxiliaire
		$this->entry(2094, '41198006', 'X', 100.0, '70100000');
		$this->entry(2094, '41198006', 'Y', -100.0, '51200000');
		$expected['41198006'] = ['un exercice dont le FEC donne un compte auxiliaire garde ses tiers', ['2094 X', '2094 Y']];

		// Une écriture validée de l'exercice ouvert
		$this->entry(2095, '41198007', 'X', 100.0, '70100000');
		$this->entry(2095, '41198007', 'Y', -100.0, '51200000');
		$this->entry(2099, '41198007', 'Y', -100.0, '10900000', self::RETAINED, TRUE, 12);
		$expected['41198007'] = ['un à-nouveau validé garde le tiers partout', ['2095 X', '2095 Y', '2099 Y']];

		// Une écriture passée dans l'outil
		$this->entry(2095, '41198008', 'X', 100.0, '70100000');
		$this->entry(2095, '41198008', 'Y', -60.0, '51200000');
		$this->entry(2099, '41198008', 'Y', -40.0, '51200000', self::MANUAL);
		$expected['41198008'] = ['une écriture passée dans l\'outil garde le tiers partout', ['2095 X', '2095 Y', '2099 Y']];

		// L'à-nouveau nommé d'un FEC dont l'exercice d'avant n'est pas repris
		$this->entry(2098, '41198009', 'X', 100.0, '70100000');
		$this->entry(2098, '41198009', 'Y', -40.0, '10900000', self::FEC, TRUE);
		$this->entry(2098, '41198009', 'Y', -10.0, '51200000');
		$expected['41198009'] = ['un à-nouveau repris dont l\'origine n\'est pas importée garde son tiers', ['2098 X', '2098 Y', '2098 Y']];

		// Le tiers du premier compte, facturé sur celui-ci
		$this->entry(2095, '40198010', 'Y', 20.0, '60100000');
		$this->entry(2095, '40198010', 'X', -50.0, '60100000');
		$expected['40198010'] = ['un tiers se juge compte par compte', ['2095 Y', '2095 X']];

		// Un exercice clos sans import au milieu de la suite
		$this->entry(2096, '41198011', 'X', 100.0, '70100000');
		$this->entry(2096, '41198011', 'Y', -100.0, '51200000');
		$this->entry(2097, '41198011', 'Y', -100.0, '10900000', self::RETAINED, TRUE);
		$expected['41198011'] = ['un exercice clos sans import garde le tiers partout', ['2096 X', '2096 Y', '2097 Y']];

		// Un tiers soldé à côté de deux tiers de sens contraire
		$this->entry(2096, '41198012', 'X', 100.0, '70100000');
		$this->entry(2096, '41198012', 'V', -30.0, '70100000');
		$this->entry(2096, '41198012', 'Y', 25.0, '10900000', self::RETAINED, TRUE);
		$this->entry(2096, '41198012', 'Y', -25.0, '51200000');
		$expected['41198012'] = ['un tiers soldé garde son nom', ['2096 X', '2096 V', '2096 Y', '2096 Y']];

		// Une contrepartie qui n'est ni une facture ni la trésorerie
		$this->entry(2095, '41198013', 'X', 100.0, '70100000');
		$this->entry(2095, '41198013', 'Y', -100.0, '46700000');
		$expected['41198013'] = ['une opération diverse n\'est pas un règlement', ['2095 X', '2095 Y']];

		// Un tiers que la structure ou le cabinet tient en compte auxiliaire
		$this->entry(2095, '41198014', 'X', 100.0, '70100000');
		$this->entry(2095, '41198014', 'A', -100.0, '51200000');
		// Sans build() : le numéro d'un compte auxiliaire est ce que l'import pose d'un CompAuxNum.
		\thirdParty\ThirdParty::model()->update($this->getThirdParty('A'), ['customerAccountNumber' => '411ZQX14']);
		$expected['41198014'] = ['un tiers à compte auxiliaire garde son nom', ['2095 X', '2095 A']];

		// Un remboursement au client, sans avoir, face à l'avance d'un autre
		$this->entry(2095, '41198015', 'Y', 45.0, '51200000');
		$this->entry(2095, '41198015', 'X', -45.0, '70100000');
		$expected['41198015'] = ['un tiers réglé dans le sens d\'une facture garde son nom', ['2095 Y', '2095 X']];

		// Un règlement qui constate la TVA sur les encaissements
		$this->entry(2095, '41198016', 'X', 100.0, '70100000');
		$this->entry(2095, '41198016', 'Y', -100.0, ['51200000' => 120.0, '44571000' => -20.0]);
		$expected['41198016'] = ['un règlement qui porte de la TVA reste un règlement', ['2095 X', '2095 -']];

		// Un avoir de TVA seule
		$this->entry(2095, '40198017', 'X', -50.0, '60100000');
		$this->entry(2095, '40198017', 'Y', 20.0, '44566000');
		$expected['40198017'] = ['un avoir de TVA seule garde son tiers', ['2095 X', '2095 Y']];

		// Un règlement que la facture sans tiers du compte absorbe déjà au bilan
		$this->entry(2095, '41198018', NULL, 100.0, '70100000');
		$this->entry(2095, '41198018', 'X', -60.0, '70100000');
		$this->entry(2095, '41198018', 'Y', -70.0, '51200000');
		$this->entry(2095, '41198018', 'V', 50.0, '70100000');
		$expected['41198018'] = ['un nom dont le retrait ne change rien au bilan reste', ['2095 -', '2095 X', '2095 Y', '2095 V']];

		// Un achat payé dans l'écriture même de sa facture, pour plus que son montant
		$this->entry(2095, '40198019', 'X', -50.0, '60100000');
		$this->entry(2095, '40198019', 'Y', 30.0, ['60100000' => 70.0, '51200000' => -100.0]);
		$expected['40198019'] = ['une facture payée dans la même écriture garde son tiers', ['2095 X', '2095 Y']];

		// Une facture de classe 3 payée dans la même écriture, pour plus que son montant
		$this->entry(2095, '40198020', 'X', -50.0, '60100000');
		$this->entry(2095, '40198020', 'Y', 30.0, ['31000000' => 70.0, '51200000' => -100.0]);
		$expected['40198020'] = ['une facture de stock payée dans la même écriture garde son tiers', ['2095 X', '2095 Y']];

		// Un règlement payé en partie par un associé, un autre par l'exploitant
		$this->entry(2095, '40198021', 'X', -150.0, '60100000');
		$this->entry(2095, '40198021', 'Y', 100.0, ['51200000' => -60.0, '45510000' => -40.0]);
		$this->entry(2095, '40198021', 'Z', 50.0, ['51200000' => -20.0, '10800000' => -30.0]);
		$expected['40198021'] = ['un règlement payé en partie par l\'exploitant ou un associé reste un règlement', ['2095 X', '2095 -', '2095 -']];

		// L'à-nouveau du FEC est la seule trace de la facture : le cabinet n'a nommé le tiers qu'à l'ouverture
		$this->entry(2095, '40198022', 'X', -200.0, '60100000');
		$this->entry(2096, '40198022', 'X', -100.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '40198022', 'Y', -100.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '40198022', 'Y', 130.0, '51200000');
		$expected['40198022'] = ['un à-nouveau du FEC dans le sens d\'une facture garde le tiers', ['2095 X', '2096 X', '2096 Y', '2096 Y']];

		// Le même, pour un client
		$this->entry(2095, '41198023', 'X', 200.0, '70100000');
		$this->entry(2096, '41198023', 'X', 100.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '41198023', 'Y', 100.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '41198023', 'Y', -130.0, '51200000');
		$expected['41198023'] = ['un à-nouveau du FEC débiteur garde le client', ['2095 X', '2096 X', '2096 Y', '2096 Y']];

		// L'à-nouveau reconduit un solde de même sens, né d'un remboursement
		$this->entry(2095, '40198024', 'X', -200.0, '60100000');
		$this->entry(2095, '40198024', 'Y', -100.0, '51200000');
		$this->entry(2096, '40198024', 'X', -200.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '40198024', 'Y', -100.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '40198024', 'Y', 130.0, '51200000');
		$expected['40198024'] = ['un à-nouveau qui reconduit un solde se juge sur ses écritures d\'origine', ['2095 X', '2095 -', '2096 X', '2096 -', '2096 -']];

		// L'à-nouveau du FEC dépasse le solde qu'il reconduit : l'excédent est une facture dont il est la seule trace
		$this->entry(2095, '40198028', 'X', -200.0, '60100000');
		$this->entry(2095, '40198028', 'Y', -100.0, '51200000');
		$this->entry(2096, '40198028', 'X', -200.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '40198028', 'Y', -100.01, '10900000', self::FEC, TRUE);
		$this->entry(2096, '40198028', 'Y', 130.0, '51200000');
		$expected['40198028'] = ['un à-nouveau plus grand que le solde reconduit garde le tiers partout', ['2095 X', '2095 Y', '2096 X', '2096 Y', '2096 Y']];

		// Le même solde, reconduit en trois lignes dont une dans l'autre sens
		$this->entry(2095, '41198029', 'X', 200.0, '70100000');
		$this->entry(2095, '41198029', 'Y', 100.0, '51200000');
		$this->entry(2096, '41198029', 'X', 200.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '41198029', 'Y', 90.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '41198029', 'Y', 40.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '41198029', 'Y', -30.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '41198029', 'Y', -130.0, '51200000');
		$expected['41198029'] = ['un solde reconduit en plusieurs lignes se compare en entier', ['2095 X', '2095 -', '2096 X', '2096 -', '2096 -', '2096 -', '2096 -']];

		// Deux lignes qui, ensemble seulement, dépassent le solde
		$this->entry(2095, '41198030', 'X', 200.0, '70100000');
		$this->entry(2095, '41198030', 'Y', 100.0, '51200000');
		$this->entry(2096, '41198030', 'X', 200.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '41198030', 'Y', 70.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '41198030', 'Y', 60.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '41198030', 'Y', -150.0, '51200000');
		$expected['41198030'] = ['deux à-nouveaux qui dépassent ensemble le solde gardent le tiers', ['2095 X', '2095 Y', '2096 X', '2096 Y', '2096 Y', '2096 Y']];

		// L'à-nouveau du FEC reconduit un règlement
		$this->entry(2095, '40198025', 'X', -100.0, '60100000');
		$this->entry(2095, '40198025', 'Y', 40.0, '51200000');
		$this->entry(2096, '40198025', 'X', -100.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '40198025', 'Y', 40.0, '10900000', self::FEC, TRUE);
		$expected['40198025'] = ['un à-nouveau du FEC dans le sens d\'un règlement suit le règlement', ['2095 X', '2095 -', '2096 X', '2096 -']];

		// Un règlement que le cabinet n'a nommé qu'à l'ouverture : l'à-nouveau n'est la trace d'aucune facture
		$this->entry(2095, '40198027', 'X', -100.0, '60100000');
		$this->entry(2095, '40198027', NULL, 40.0, '51200000');
		$this->entry(2096, '40198027', 'X', -100.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '40198027', 'Y', 40.0, '10900000', self::FEC, TRUE);
		$this->entry(2096, '40198027', 'Y', 20.0, '51200000');
		$expected['40198027'] = ['un règlement nommé à la seule ouverture ne garde pas son nom', ['2095 X', '2095 -', '2096 X', '2096 -', '2096 -']];

		// Les à-nouveaux du FEC se jugent ensemble, face au solde de clôture : [clôture, à-nouveaux, règlement suivant]. Une
		// facture est ce qu'ils ajoutent, au crédit, au solde créditeur de la clôture.
		foreach([
			'40198031' => ['des à-nouveaux débiteurs ensemble ne portent pas de facture', [40.0], [-10.0, 50.0], NULL, FALSE],
			'40198032' => ['un règlement reconduit en partie n\'en porte pas', [40.0], [30.0], NULL, FALSE],
			'40198033' => ['un solde créditeur reconduit en partie n\'en porte pas', [-30.0], [-10.0], 50.0, FALSE],
			'40198034' => ['l\'excédent sur un solde créditeur en est une', [-30.0], [-50.0], 90.0, TRUE],
			'40198035' => ['un à-nouveau créditeur après un solde débiteur en est une', [40.0], [-10.0], 30.0, TRUE],
			'40198036' => ['un à-nouveau créditeur après un solde nul en est une', [-30.0, 30.0], [-10.0], 30.0, TRUE],
			'40198037' => ['des à-nouveaux débiteurs ensemble, après un solde nul, n\'en portent pas', [-30.0, 30.0], [-10.0, 50.0], NULL, FALSE],
			'40198038' => ['les à-nouveaux d\'un tiers absent l\'année d\'avant se jugent un par un', [], [-10.0, 50.0], 20.0, TRUE],
			'40198039' => ['des à-nouveaux débiteurs ensemble, sous le solde de clôture, n\'en portent pas', [40.0], [-10.0, 30.0], NULL, FALSE],
		] as $accountLabel => [$case, $closing, $openings, $settlement, $isKept]) {

			$accountLabel = (string)$accountLabel;

			$this->entry(2095, $accountLabel, 'X', -200.0, '60100000');

			foreach($closing as $amount) {
				$this->entry(2095, $accountLabel, 'Y', $amount, '51200000');
			}

			$this->entry(2096, $accountLabel, 'X', -200.0, '10900000', self::FEC, TRUE);

			foreach($openings as $amount) {
				$this->entry(2096, $accountLabel, 'Y', $amount, '10900000', self::FEC, TRUE);
			}

			if($settlement !== NULL) {
				$this->entry(2096, $accountLabel, 'Y', $settlement, '51200000');
			}

			$name = $isKept ? 'Y' : '-';

			$expected[$accountLabel] = [$case, [
				'2095 X',
				...array_fill(0, count($closing), '2095 '.$name),
				'2096 X',
				...array_fill(0, count($openings) + ($settlement === NULL ? 0 : 1), '2096 '.$name),
			]];

		}

		// Un règlement dans un exercice à compte auxiliaire, un autre dans l'exercice qui n'en a pas
		$this->entry(2094, '41198026', 'Y', -40.0, '51200000');
		$this->entry(2095, '41198026', 'X', 100.0, '70100000');
		$this->entry(2095, '41198026', 'Y', -60.0, '51200000');
		$expected['41198026'] = ['un tiers tenu en compte auxiliaire une année garde son nom partout', ['2094 Y', '2095 X', '2095 Y']];

		$namedBefore = $this->getNamed();

		[$unresolved, $lines] = $this->strip();

		$namedAfter = $this->getNamed();
		$removed = array_filter(array_map(fn(int $year) => array_diff_key($namedBefore[$year], $namedAfter[$year] ?? []), array_combine(array_keys($namedBefore), array_keys($namedBefore))));
		ksort($removed);

		$this->assertTrue(count($removed) >= 3, 'des noms partent dans plusieurs exercices : '.implode(', ', array_keys($removed)));
		$this->assertEquals($removed, $this->getTraces(), 'le journal garde le tiers de chaque écriture qui a perdu le sien, et d\'aucune autre');

		foreach($expected as $accountLabel => [$case, $linesExpected]) {
			$this->assertEquals($linesExpected, $this->getLines((string)$accountLabel), $accountLabel.' : '.$case);
		}

		$this->assertEquals([['41198005', $this->getThirdParty('Y')['id'], 90.0]], $unresolved, 'seul le règlement du dernier exercice repris est à trancher');

		$label = fn(int $year) => 'Exercice '.$this->cFinancialYear[$year]->getLabel();

		$this->assertContainsLine($label(2095).', clos, dont le bilan change : compte 41198001, 100,00 à l\'actif et au passif du bilan, 0,00 après l\'étape', $lines);
		$this->assertContainsLine($label(2096).', clos, dont le bilan change : compte 41198002, 100,00 à l\'actif et au passif du bilan, 0,00 après l\'étape', $lines);
		$this->assertContainsLine($label(2095).' : compte 40198003, 30,00 à l\'actif et au passif du bilan, 30,00 après l\'étape', $lines);

		[$unresolved, $lines] = $this->strip([$this->getThirdParty('Y')['id']]);

		$this->assertEquals([], $unresolved, 'un acompte tranché n\'est plus à trancher');

		foreach($expected as $accountLabel => [, $linesExpected]) {
			$this->assertEquals($linesExpected, $this->getLines((string)$accountLabel), $accountLabel.' : un second passage ne change rien');
		}

		$this->assertEquals($removed, $this->getTraces(), 'un second passage ne trace rien');

	}

	/**
	 * Un exercice importé ouvert puis clos dans OTF : ses écritures ne changent plus, les règlements y gardent leur nom.
	 * Le même compte, dans un exercice clos par son import, le perd.
	 */
	public function testAYearClosedInOtfKeepsItsNames(): void {

		$this->stage(FinancialYear::CASH);

		// Par le modèle : l'état que l'import a laissé, build() ne le reçoit pas
		$affected = Import::model()
			->whereFinancialYear($this->cFinancialYear[2095])
			->update(['financialYearStatus' => Import::OPEN]);

		$this->assertEquals(1, $affected, 'le décor porte l\'import de 2095');

		foreach([2095 => '41198001', 2096 => '41198002'] as $year => $accountLabel) {
			$this->entry($year, $accountLabel, 'X', 100.0, '70100000');
			$this->entry($year, $accountLabel, 'Y', -100.0, '51200000');
		}

		[, $lines] = $this->strip();

		$this->assertEquals(['2095 X', '2095 Y'], $this->getLines('41198001'), 'clos dans OTF, l\'exercice garde ses noms');
		$this->assertEquals(['2096 X', '2096 -'], $this->getLines('41198002'), 'clos par son import, le règlement perd le sien');
		$this->assertContainsLine('Exercice '.$this->cFinancialYear[2095]->getLabel().' : compte 41198001, 100,00 à l\'actif et au passif du bilan, 100,00 après l\'étape', $lines);

	}

	private function assertContainsLine(string $expected, array $lines): void {

		$this->assertEquals(1, count(array_keys($lines, $expected, TRUE)), 'le compte rendu porte « '.$expected.' » : '.implode(' / ', $lines));

	}

}
