<?php
namespace journal;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Valider les écritures jusqu'à celle-ci », joué par sa page (`journal/operation:doLock`) aux quatre régimes.
 *
 * Une écriture sans pièce arrête la validation, qu'on la demande elle-même, une autre du même jour ou une plus tardive qui
 * ont la leur, et aucune ne reçoit de numéro, pas même celles qui la précèdent. La pièce renseignée, la même demande
 * numérote les écritures dans l'ordre jusqu'à celle qui est demandée : la suivante du même jour, celles d'après et celles
 * d'un autre exercice restent à valider, avec ou sans pièce. Au livre des recettes, le geste n'existe pas.
 *
 * Les gardes seules sont dans `LockView`, ce qui tient lieu de pièce dans `proof/MissingDocument`, la suite des numéros
 * dans `SetNumbers`.
 *
 * Le décor : 2025 et 2026 de F1, vidés dans la transaction de leurs écritures, puis celles que le cas y pose.
 *
 * Lancement : dev/test package=journal file=LockPage
 */
class LockPageTest extends HistoryFixtureTest {

	use \structure\PageReplayFixture;

	private \financialYear\FinancialYear $eFinancialYear;

	public function tearDown(): void {

		parent::tearDown();

		// L'assujettissement part avec la transaction, mais le mémo des réglages survit au cas
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	public function testLockingStopsAtTheOperationAskedFor(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->openYear($accountingMode, $hasVat);

			// Les dernières sont créées avant les autres : l'ordre des numéros est celui des dates, pas de la saisie
			$groups = [
				'mai' => $this->createGroup('2026-05-04', 'FA-5'),
				'avril' => $this->createGroup('2026-04-02', NULL),
				'mars' => $this->createGroup('2026-03-20', NULL),
				'mars, suivante' => $this->createGroup('2026-03-20', 'FA-3'),
				'janvier' => $this->createGroup('2026-01-10', 'FA-1'),
				'2025' => $this->createGroup('2026-01-02', NULL),
			];

			// Déplacée une fois créée : 2025 est clos, la saisie le refuse
			Operation::model()
				->whereHash($groups['2025']->first()['hash'])
				->update(['financialYear' => $this->financialYearByYear('2025'), 'date' => '2025-12-31']);

			$pending = array_fill_keys(array_keys($groups), ['à valider', 'à valider']);
			$locks = $this->getLocks();

			$this->assertEquals($pending, $this->getNumbers($groups), $label.' : tout est à valider');

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {

				$this->assertRefusedBy('acceptLockView', $this->lock($groups['janvier']), $label);
				$this->assertEquals([$pending, $locks], [$this->getNumbers($groups), $this->getLocks()], $label.' : rien n\'est validé');

				return;

			}

			foreach(['mars', 'mars, suivante', 'mai'] as $asked) {

				$thrown = $this->lock($groups[$asked]);

				$this->assertTrue(($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Operation::validate.missingDocument')), $label.', jusqu\'à '.$asked.' : la pièce qui manque à mars arrête la validation ('.$this->describeThrown($thrown).')');
				$this->assertEquals([$pending, $locks], [$this->getNumbers($groups), $this->getLocks()], $label.', jusqu\'à '.$asked.' : aucune écriture n\'est validée, celle de janvier non plus');

			}

			Operation::model()
				->whereHash($groups['mars']->first()['hash'])
				->update(['document' => 'FA-2']);

			$this->assertLocked('Operation::groups.validated', $this->lock($groups['mars']), $label.' : la même demande, pièce renseignée');

			$locks[] = $this->eFinancialYear['id'].' 2026-03-20';

			$expected = array_replace($pending, [
				'janvier' => ['1 validée', '1 validée'],
				'mars' => ['2 validée', '2 validée'],
			]);

			$this->assertEquals([$expected, $locks], [$this->getNumbers($groups), $this->getLocks()], $label.' : janvier et mars sont numérotés, ni la suivante du même jour, ni avril, ni mai, ni 2025');

			// Le panneau resté ouvert, renvoyé
			$this->assertRefusedBy('acceptWrite', $this->lock($groups['mars']), $label.' : une écriture déjà validée');

			$this->assertLocked('Operation::group.validated', $this->lock($groups['mars, suivante']), $label.' : la suivante du même jour');

			$locks[] = $this->eFinancialYear['id'].' 2026-03-20';
			$expected['mars, suivante'] = ['3 validée', '3 validée'];

			$this->assertEquals([$expected, $locks], [$this->getNumbers($groups), $this->getLocks()], $label.' : elle prend le numéro qui suit, les autres gardent le leur');

		});

	}

	private function assertLocked(string $message, \Throwable $thrown, string $label): void {

		$this->assertTrue($thrown instanceof \ReloadAction, $label.' passe ('.$this->describeThrown($thrown).')');

		if($thrown instanceof \ReloadAction) {
			$this->assertEquals($message, new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown), $label.', et son message dit combien');
		}

	}

	private function assertRefusedBy(string $accept, \Throwable $thrown, string $label): void {
		$this->assertTrue(($thrown instanceof \NotExpectedAction and str_contains((string)$this->getRefusedText($thrown), $accept)), $label.' ne se valide pas ('.$this->describeThrown($thrown).')');
	}

	private function lock(\Collection $cOperation): \Throwable {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get();

		return $this->replayPage('journal/operation', 'doLock', 'POST', $eUser, [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$cOperation->first()['id'],
		]);

	}

	/** Un achat réglé, sur deux lignes de 2026, avec cette pièce ou sans. */
	private function createGroup(string $date, ?string $document): \Collection {

		$cOperation = self::operations($this->eFinancialYear, [['606', Operation::DEBIT, 42.50], ['512', Operation::CREDIT, 42.50]], $date);

		Operation::model()
			->whereHash($cOperation->first()['hash'])
			->update(['document' => $document]);

		return $cOperation;

	}

	/** Chaque ligne relue en base, par écriture : son numéro et « validée » si elle porte sa date, « à valider » sans aucun des deux. */
	private function getNumbers(array $groups): array {

		return array_map(
			fn(\Collection $cOperation) => Operation::model()
				->select(['number', 'validatedAt'])
				->whereHash($cOperation->first()['hash'])
				->sort(['id' => SORT_ASC])
				->getCollection()
				->makeArray(fn(Operation $eOperation) => implode(' ', array_filter([$eOperation['number'], $eOperation['validatedAt'] === NULL ? NULL : 'validée'])) ?: 'à valider'),
			$groups
		);

	}

	/** Les validations au journal : l'exercice, et le jour jusqu'où elles vont. */
	private function getLocks(): array {

		return \securing\Log::model()
			->select(['data'])
			->whereEvent(\securing\LogSetting::EVENT_FINANCIAL_YEAR_LOCK)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\securing\Log $eLog) => $eLog['data']['financialYear']['id'].' '.$eLog['data']['to']);

	}

	/**
	 * 2026 sous ce régime, sans aucune écriture, et 2025 non plus.
	 *
	 * @return string Le régime, pour les messages
	 */
	private function openYear(string $accountingMode, bool $hasVat): string {

		$eFinancialYear = $this->financialYearByYear('2026');

		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => $accountingMode,
			'accountingType' => ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) ? \financialYear\FinancialYear::CASH : \financialYear\FinancialYear::ACCRUAL,
		]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		// Sans build() : il refuse un changement daté non confirmé, que ce décor ne pose pas
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);

		$this->eFinancialYear = $this->financialYearByYear('2026');

		Operation::model()
			->whereFinancialYear('IN', [$this->eFinancialYear, $this->financialYearByYear('2025')])
			->delete();

		return $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

	}

}
?>
