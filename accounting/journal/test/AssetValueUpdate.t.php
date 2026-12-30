<?php
namespace journal;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Une dépense rattachée en complément a changé la valeur de sa fiche. Le formulaire de modification ne s'ouvre pas sur son
 * groupe, et l'envoi le refuse aussi : une date, un montant, un compte, un sens ou un exercice réécrits quitteraient
 * ensuite la fiche sur d'autres montants que ceux qu'elle a reçus.
 *
 * Les autres rattachements laissent l'écriture modifiable. La dépense garde sa correction sur place (libellé, pièce et
 * tiers) et se modifie de nouveau une fois dissociée.
 *
 * Les pages sont rejouées pour de vrai, dans les quatre régimes. Pas joué ici : un rattachement validé pendant l'envoi, que
 * seules deux connexions montrent.
 *
 * Structure F1 du décor, exercices 2026 et 2027 ouverts.
 *
 * Lancement : dev/test package=journal file=AssetValueUpdate
 */
class AssetValueUpdateTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const REFUSAL = ['Operation::notUpdatable'];

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-12-15 12:00:00'); // Le livre des recettes ouvre l'exercice d'une date à trois mois au plus

		\user\ConnectionLib::setOnline(\asset\AssetFixtureTest::getUserByStructure($this->eStructure));

	}

	private function setTenue(string $accountingMode, bool $hasVat): string {

		$this->setRegime($accountingMode, $hasVat);

		\financialYear\FinancialYear::model()->whereStartDate('>', '2027-12-31')->delete(); // Celui qu'un régime précédent a ouvert
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

		foreach(['2026', '2027'] as $year) {
			$this->assertDecorPresent($this->findFinancialYearByYear($year)->acceptAdd(), 'l\'exercice '.$year.' est ouvert');
		}

		return self::getRegimeLabel($accountingMode, $hasVat);

	}

	private function createAsset(): \asset\Asset {
		return \asset\AssetFixtureTest::asset($this->findFinancialYearByYear('2026'), ['value' => 2000.0, 'description' => 'Matériel']);
	}

	/** Une dépense de 300 € au compte du bien et sa contrepartie, dans un même groupe. */
	private function createGroup(bool $isExpenseLast = FALSE): \Collection {

		$hash = OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE);
		$types = ['21540000' => Operation::DEBIT, '60640000' => Operation::CREDIT];

		foreach($isExpenseLast ? array_reverse($types, TRUE) : $types as $accountLabel => $type) {

			OperationLib::createFromValues([
				'financialYear' => $this->findFinancialYearByYear('2026')['id'],
				'date' => '2026-03-10',
				'accountNumber' => mb_substr((string)$accountLabel, 0, 3),
				'accountLabel' => (string)$accountLabel,
				'journalCode' => JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_OD)['id'],
				'hash' => $hash,
				'description' => 'Dépense',
				'type' => $type,
				'amount' => 300.0,
			]);

		}

		return $this->getGroup($hash);

	}

	/** Les lignes dans l'ordre de leur création. */
	private function getGroup(string $hash): \Collection {

		return Operation::model()
			->select(Operation::getSelection())
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function replay(string $page, ?string $name, array $input, string $method = 'POST'): \Throwable {
		return $this->replayPage($page, $name, $method, \user\ConnectionLib::getOnline(), $input + ['structure' => (string)$this->eStructure['id']]);
	}

	private function attach(Operation $eOperation, \asset\Asset $eAsset, string $label): void {

		$thrown = $this->replay('asset/index', 'doAttach', ['id' => $eOperation['id'], 'mode' => OperationAsset::ADD, 'asset' => $eAsset['id'], 'amount' => 300.0]);

		$this->assertEquals(\ReloadAction::class, $thrown::class, $label.'la dépense se rattache : '.$this->describeThrown($thrown));

	}

	/** Ce que poste le formulaire de modification pour le groupe tel qu'il est. */
	private function getInput(\Collection $cOperation): array {

		$input = [
			'hash' => $cOperation->first()['hash'],
			'financialYear' => (string)$cOperation->first()['financialYear']['id'],
			'journalCode' => (string)$cOperation->first()['journalCode']['id'],
		];

		foreach($cOperation as $eOperation) {

			$input['id'][] = (string)$eOperation['id'];
			$input['vatValue'][] = '0';
			$input['vatRate'][] = '0';
			$input['vatRule'][] = Operation::VAT_HC;
			$input['thirdParty'][] = '';

			foreach(['date', 'accountNumber', 'accountLabel', 'description', 'document', 'type', 'amount'] as $property) {
				$input[$property][] = (string)$eOperation[$property];
			}

		}

		return $input;

	}

	/** Les refus que l'envoi rend, une liste vide quand il aboutit. */
	private function update(array $input, string $label): array {

		$thrown = $this->replay('journal/operation', 'doUpdate', $input);

		if($thrown instanceof \FailAction) {
			return array_column($thrown->getFailWatch()->get(), 1);
		}

		$this->assertEquals(\ViewAction::class, $thrown::class, $label.'l\'envoi aboutit : '.$this->describeThrown($thrown));

		return [];

	}

	/** Le groupe, le lien et la valeur, relus en base. */
	private function read(string $hash, \asset\Asset $eAsset): array {

		return [
			'operations' => $this->getGroup($hash)->makeArray(fn(Operation $e) => [$e['id'], $e['financialYear']['id'], $e['date'], $e['accountLabel'], $e['type'], (float)$e['amount'], $e['description']]),
			'links' => OperationAsset::model()
				->select(['operation', 'mode', 'amount'])
				->whereAsset($eAsset)
				->sort(['operation' => SORT_ASC])
				->getCollection()
				->makeArray(fn(OperationAsset $e) => [$e['operation']['id'], $e['mode'], (float)$e['amount']]),
			'value' => (float)\asset\Asset::model()->whereId($eAsset['id'])->getValue('value'),
			'financialYears' => \financialYear\FinancialYear::model()->count(),
		];

	}

	/** Chaque champ forgé à son tour, sur la dépense ou sur sa contrepartie seule. */
	private function getForged(): array {

		$financialYear = (string)$this->findFinancialYearByYear('2027')['id'];

		return [
			'date' => ['date' => ['2026-04-20', '2026-04-20']],
			'montant' => ['amount' => ['450', '450']],
			'compte' => ['accountNumber' => ['218', '606'], 'accountLabel' => ['21800000', '60600000']],
			'sens' => ['type' => [Operation::CREDIT, Operation::DEBIT]],
			'exercice' => ['financialYear' => $financialYear, 'date' => ['2027-02-01', '2027-02-01']],
			'exercice à créer' => ['financialYear' => $financialYear, 'date' => ['2028-02-01', '2028-02-01']],
			'contrepartie' => ['description' => ['Dépense', 'Contrepartie corrigée']],
		];

	}

	/** Refusé tant que la dépense fait la valeur de la fiche, le même envoi passe une fois qu'elle en est dissociée. */
	public function testEachRegimeAComplementIsNotRewritten(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setTenue($accountingMode, $hasVat);

			foreach($this->getForged() as $name => $forged) {

				$label = $regime.$name.', ';

				$eAsset = $this->createAsset();
				$cOperation = $this->createGroup();
				$eOperation = $cOperation->first();
				$hash = $eOperation['hash'];

				$input = $forged + $this->getInput($cOperation);

				$this->attach($eOperation, $eAsset, $label);

				$before = $this->read($hash, $eAsset);

				$this->assertEquals(2300.0, $before['value'], $label.'la valeur porte la dépense');
				$this->assertEquals([[$eOperation['id'], OperationAsset::ADD, 300.0]], array_values($before['links']), $label.'le lien aussi');

				$this->assertEquals(self::REFUSAL, $this->update($input, $label), $label.'l\'envoi est refusé');
				$this->assertEquals($before, $this->read($hash, $eAsset), $label.'rien n\'a bougé, aucun exercice n\'est né');

				$thrown = $this->replay('asset/index', 'unattach', ['id' => $eAsset['id'], 'operation' => $eOperation['id']]);

				$this->assertEquals(\ReloadAction::class, $thrown::class, $label.'la dépense se dissocie : '.$this->describeThrown($thrown));
				$this->assertEquals(2000.0, $this->read($hash, $eAsset)['value'], $label.'la fiche retrouve sa valeur');

				// En comptabilité, un exercice qui n'existe pas ne nait pas d'une saisie : l'envoi garde ce refus-là, et lui seul
				if($name === 'exercice à créer' and $accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
					$this->assertEquals(['Operation::date.check'], $this->update($input, $label), $label.'dissociée, il ne reste que la date sans exercice');
					continue;
				}

				$this->assertEquals([], $this->update($input, $label), $label.'dissociée, le même envoi passe');
				$this->assertEquals($before['financialYears'] + (int)($name === 'exercice à créer'), \financialYear\FinancialYear::model()->count(), $label.'les exercices');

				$cOperationAfter = $this->getGroup($hash);

				$this->assertEquals([$eOperation['id'], 2], [$cOperationAfter->first()['id'], $cOperationAfter->count()], $label.'sur les mêmes lignes');

				foreach(['date', 'amount', 'accountLabel', 'type', 'description'] as $property) {
					$this->assertEquals($input[$property], array_map(strval(...), $cOperationAfter->getColumn($property)), $label.'relu : '.$property);
				}

				// Deux constats de ce que le produit écrit dans ce régime, sans règle de droit en jeu. L'exercice ouvert par
				// l'envoi reprend la tenue de la structure, que le cas ne pose pas
				if($name !== 'exercice à créer') {
					$this->assertEquals($accountingMode, $cOperationAfter->first()['financialYear']['accountingMode'], $label.'la tenue de son exercice');
				}

				$this->assertEquals($hasVat ? Operation::VAT_HC : Operation::VAT_0, $cOperationAfter->last()['vatRule'], $label.'la règle de TVA de la contrepartie');

			}

		});

	}

	/** La garde lit tout le groupe : la dépense saisie après sa contrepartie n'est pas plus libre que la première ligne. */
	public function testEachRegimeAComplementOnTheSecondLineIsNotRewritten(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setTenue($accountingMode, $hasVat);

			$eAsset = $this->createAsset();
			$cOperation = $this->createGroup(isExpenseLast: TRUE);
			$eOperation = $cOperation->last();

			$this->assertEquals(Operation::DEBIT, $eOperation['type'], $regime.'la dépense est la deuxième ligne');

			$this->attach($eOperation, $eAsset, $regime);

			$before = $this->read($eOperation['hash'], $eAsset);

			$this->assertEquals([[$eOperation['id'], OperationAsset::ADD, 300.0]], array_values($before['links']), $regime.'et la fiche la porte');
			$this->assertEquals($accountingMode, $eOperation['financialYear']['accountingMode'], $regime.'la tenue de son exercice');

			$this->assertEquals(self::REFUSAL, $this->update(['amount' => ['70', '70']] + $this->getInput($cOperation), $regime), $regime.'l\'envoi est refusé');
			$this->assertEquals($before, $this->read($eOperation['hash'], $eAsset), $regime.'rien n\'a bougé');

		});

	}

	/** Glissée dans l'envoi d'un autre groupe, la dépense ne prête pas son rattachement à l'écriture créée : la valeur la compterait deux fois. */
	public function testEachRegimeAComplementOfAnotherGroupIsNotCopied(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setTenue($accountingMode, $hasVat);

			foreach(['groupe libre' => NULL, 'hash vide' => '', 'hash inconnu' => OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE)] as $name => $hashPosted) {

				$label = $regime.$name.', ';

				$eAsset = $this->createAsset();
				$eOperation = $this->createGroup()->first();
				$cOperationFree = $this->createGroup();

				$this->attach($eOperation, $eAsset, $label);

				$before = $this->read($eOperation['hash'], $eAsset);

				$this->assertEquals([2300.0, 1], [$before['value'], count($before['links'])], $label.'la fiche porte la dépense, une fois');

				$input = [
					'hash' => $hashPosted ?? $cOperationFree->first()['hash'],
					'id' => [(string)$eOperation['id'], (string)$cOperationFree->last()['id']],
					'amount' => ['900', '900'],
					'description' => [$label, $label],
				] + $this->getInput($cOperationFree);

				$this->assertEquals([], $this->update($input, $label), $label.'l\'envoi passe');

				$cOperationCreated = Operation::model()->select(['id', 'amount', 'financialYear' => ['accountingMode']])->whereDescription($label)->getCollection();

				$this->assertEquals([900.0, 900.0], array_map(floatval(...), array_values($cOperationCreated->getColumn('amount'))), $label.'il crée ses deux lignes');
				$this->assertEquals($accountingMode, $cOperationCreated->first()['financialYear']['accountingMode'], $label.'la tenue de leur exercice');
				$this->assertEquals(0, OperationAsset::model()->whereOperation('IN', $cOperationCreated->getIds())->count(), $label.'aucune n\'est rattachée');
				$this->assertEquals($before, $this->read($eOperation['hash'], $eAsset), $label.'la dépense, la fiche et ses liens n\'ont pas bougé');

			}

		});

	}

	/** Une justification, une dotation, une sortie ou un règlement n'ont rien ajouté à la valeur : l'écriture se modifie. */
	public function testEachRegimeTheOtherLinksStayUpdatable(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setTenue($accountingMode, $hasVat);

			foreach([OperationAsset::MATCH, OperationAsset::AMORTIZATION, OperationAsset::DISPOSAL, OperationAsset::SETTLEMENT] as $mode) {

				$label = $regime.$mode.', ';

				$eAsset = $this->createAsset();
				$cOperation = $this->createGroup();
				$eOperation = $cOperation->first();

				// Sans la page : elle ne pose que le mode du compte, et le cas les veut tous sur la même dépense
				$eOperationAsset = new OperationAsset(['operation' => $eOperation, 'asset' => $eAsset, 'amount' => 300.0, 'mode' => $mode]);
				OperationAsset::model()->insert($eOperationAsset);

				$input = ['description' => ['Dépense corrigée', 'Contrepartie corrigée']] + $this->getInput($cOperation);

				$this->assertEquals([], $this->update($input, $label), $label.'l\'envoi passe');
				$this->assertEquals(['Dépense corrigée', 'Contrepartie corrigée'], array_values($this->getGroup($eOperation['hash'])->getColumn('description')), $label.'et s\'enregistre');
				$this->assertEquals($hasVat ? Operation::VAT_HC : Operation::VAT_0, $this->getGroup($eOperation['hash'])->last()['vatRule'], $label.'la règle de TVA de la contrepartie');

			}

		});

	}

	/** Ce que l'écran laisse corriger sur la dépense rattachée ne touche ni son montant ni sa date, et reste ouvert. */
	public function testEachRegimeTheComplementKeepsItsQuickFixes(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setTenue($accountingMode, $hasVat);

			$eAsset = $this->createAsset();
			$cOperation = $this->createGroup();
			$eOperation = $cOperation->first();
			$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Tiers du décor '.uniqid()]);

			\thirdParty\ThirdPartyLib::create($eThirdParty);

			$this->attach($eOperation, $eAsset, $regime);

			$thrown = $this->replay('journal/operation', 'update', ['id' => $eOperation['id']], 'GET');
			$this->assertEquals(\NotExpectedAction::class, $thrown::class, $regime.'le formulaire ne s\'ouvre pas : '.$this->describeThrown($thrown));

			foreach(['description' => 'Libellé précisé', 'document' => 'FA-2026', 'thirdParty' => (string)$eThirdParty['id']] as $property => $value) {

				$thrown = $this->replay('/@module/journal/Operation/doQuick', NULL, ['id' => $eOperation['id'], 'property' => $property, $property => $value]);

				$corrected = $this->getGroup($eOperation['hash'])->first()[$property];

				$this->assertEquals($value, (string)($corrected instanceof \Element ? $corrected['id'] : $corrected), $regime.$property.' se corrige sur place : '.$this->describeThrown($thrown));

			}

			$thrown = $this->replay('journal/operation', 'doUpdateProperty', ['ids' => [$eOperation['id']], 'property' => ['document'], 'document' => 'FA-2027']);

			$this->assertEquals(['FA-2027', 'FA-2027'], array_values($this->getGroup($eOperation['hash'])->getColumn('document')), $regime.'la pièce du groupe se change en masse : '.$this->describeThrown($thrown));

			$after = $this->read($eOperation['hash'], $eAsset);

			$this->assertEquals([2300.0, 1], [$after['value'], count($after['links'])], $regime.'la fiche et son lien n\'ont pas bougé');
			$this->assertEquals($accountingMode, $this->getGroup($eOperation['hash'])->first()['financialYear']['accountingMode'], $regime.'la tenue de son exercice');

		});

	}

}
?>
