<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le panneau d'attribution ou de rattachement resté ouvert pendant qu'une autre fenêtre traitait l'opération bancaire. La
 * page répondait par une erreur sans phrase : chaque geste dit maintenant ce que l'opération est devenue
 * (`CashflowLib::validateAllocate()`), dans toutes les tenues. Rouvert, l'un ou l'autre panneau mène à la liste des
 * opérations. Un membre qui ne fait que consulter la comptabilité est refusé sur son droit, et n'apprend rien de
 * l'opération.
 *
 * Lancement : dev/test package=bank file=CashflowTreatedElsewhere
 */
class CashflowTreatedElsewhereTest extends BankFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	/** Un membre de F1 qui n'en est pas l'administrateur. Le décor ne lui donne aucun accès à la comptabilité : le cas pose son droit. */
	const EMAIL_MEMBER = 'decor.f1.observateur@example.org';

	/** Les gestes d'un panneau ouvert, qui disent leur refus. */
	private const ROUTES = [
		'selectPattern' => 'POST',
		'doAllocate' => 'POST',
		'doAllocateGroup' => 'POST',
		'calculateAttach' => 'GET',
		'doAttach' => 'POST',
	];

	/** Les deux panneaux, qui mènent à la liste. */
	private const PANELS = [
		'allocate' => 'GET',
		'attach' => 'GET',
	];

	private const STATES = [
		'allocated' => [['status' => Cashflow::ALLOCATED], 'Cette opération bancaire est déjà enregistrée en comptabilité. Rechargez la page pour la voir à jour.'],
		'reconciliated' => [['reconciliationStatus' => Cashflow::TOTAL], 'Cette opération bancaire est déjà rapprochée. Rechargez la page pour la voir à jour.'],
		'deleted' => [['status' => Cashflow::DELETED], 'Cette opération bancaire est supprimée. Rechargez la page pour la voir à jour.'],
	];

	public function testEachRegime(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$accountingTypes = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS)
				? [\financialYear\FinancialYear::CASH]
				: [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH];

			foreach($accountingTypes as $accountingType) {

				$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, $accountingType);

				foreach(self::ROUTES as $route => $method) {

					$label = $accountingMode.', '.$accountingType.($hasVat ? ', assujettie' : ', non assujettie').', '.$route;

					foreach(self::STATES as $state => [$values, $message]) {

						$eCashflow = $this->createTreated($values);
						$thrown = $this->replay($route, $method, $eCashflow);

						$this->assertEquals([['Cashflow::allocate.'.$state], [$message]], [$this->getFails($thrown), $this->getMessages($thrown)], $label.', '.$state.', '.$this->describeThrown($thrown));
						$this->assertEquals(0, \journal\OperationCashflow::model()->whereCashflow($eCashflow)->count(), $label.', '.$state.' : rien n\'est écrit');

					}

					// L'opération qui attend n'est arrêtée par aucun des trois : ce que la page refuse ensuite tient à l'envoi, vide
					$fails = $this->getFails($this->replay($route, $method, $this->createTreated([])));

					$this->assertEquals([], array_values(array_intersect($fails, array_map(fn(string $state) => 'Cashflow::allocate.'.$state, array_keys(self::STATES)))), $label.' : une opération qui attend');

				}

				foreach(self::PANELS as $route => $method) {
					$this->checkPanel($route, $method, $accountingMode.', '.$accountingType.($hasVat ? ', assujettie' : ', non assujettie').', '.$route);
				}

			}

		});

	}

	/** Une redirection provisoire : la même adresse rouvre le panneau une fois l'opération de nouveau en attente. */
	private function checkPanel(string $route, string $method, string $label): void {

		foreach(self::STATES as $state => [$values]) {

			$thrown = $this->replay($route, $method, $this->createTreated($values));

			if($this->assertTrue($thrown instanceof \RedirectAction, $label.', '.$state.' : le panneau mène ailleurs, '.$this->describeThrown($thrown)) === FALSE) {
				continue;
			}

			$this->assertEquals(
				['/'.$this->eStructure['id'].'/banque/operations', 'HTTP/1.1 302 Found'],
				array_map(fn(string $property) => new \ReflectionProperty(\RedirectAction::class, $property)->getValue($thrown), ['url', 'httpStatus']),
				$label.', '.$state.' : à la liste des opérations'
			);

		}

		$thrown = $this->replay($route, $method, $this->createTreated([]));

		$this->assertTrue($thrown instanceof \ViewAction and new \ReflectionProperty(\ViewAction::class, 'path')->getValue($thrown) === NULL, $label.' : une opération qui attend ouvre le panneau, '.$this->describeThrown($thrown));

	}

	/**
	 * Tenir la comptabilité est exigé à l'entrée de la page (`canManageAccounting`), que l'opération attende ou non. Les
	 * quatre gestes en POST l'exigent aussi de l'opération (`Cashflow::canWrite()`). Les deux panneaux et `calculateAttach`
	 * n'ont que le contrôle de la page : `Cashflow::canRead()` admet le membre qui consulte.
	 */
	public function testObserver(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::ACCRUAL);

		foreach(self::ROUTES + self::PANELS as $route => $method) {

			$this->checkManager($route, $method);

			foreach(['sans accès à la comptabilité' => \structure\Role::DENIED, 'qui la consulte' => \structure\Role::LIMITED] as $right => $accounting) {

				foreach(['en attente' => [], 'déjà traitée' => ['status' => Cashflow::ALLOCATED]] as $name => $values) {

					$label = $route.', opération '.$name.', membre '.$right;

					$eCashflow = $this->createTreated($values);
					$thrown = $this->replayRight($route, $method, $eCashflow, $accounting);

					$this->assertTrue($thrown instanceof \NotAllowedAction, $label.' : '.$this->describeThrown($thrown));
					$this->assertEquals(
						[$values['status'] ?? Cashflow::WAITING, 0],
						[CashflowLib::getById($eCashflow['id'])['status'], \journal\OperationCashflow::model()->whereCashflow($eCashflow)->count()],
						$label.' : rien n\'est écrit'
					);

				}

			}

		}

	}

	/** Le témoin : le même compte, en gestion, passe le contrôle du droit, et c'est l'état de l'opération qui lui répond. */
	private function checkManager(string $route, string $method): void {

		$thrown = $this->replayRight($route, $method, $this->createTreated([]), \structure\Role::FULL);

		$this->assertTrue($thrown instanceof \NotAllowedAction === FALSE, $route.', opération en attente, membre qui gère : '.$this->describeThrown($thrown));

		$thrown = $this->replayRight($route, $method, $this->createTreated(['status' => Cashflow::ALLOCATED]), \structure\Role::FULL);
		$label = $route.', opération déjà traitée, membre qui gère : '.$this->describeThrown($thrown);

		if(isset(self::PANELS[$route])) {
			$this->assertTrue($thrown instanceof \RedirectAction, $label);
		} else {
			$this->assertEquals(['Cashflow::allocate.allocated'], $this->getFails($thrown), $label);
		}

	}

	/** L'opération telle que l'autre fenêtre la laisse. */
	private function createTreated(array $values): Cashflow {

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -57.30, 'Opération traitée ailleurs');

		// Par le modèle : seul l'état que la page relit compte, et non le geste qui l'a posé
		if($values !== []) {
			Cashflow::model()->update($eCashflow, $values);
		}

		return $eCashflow;

	}

	private function replay(string $route, string $method, Cashflow $eCashflow, string $email = self::EMAIL_ADMIN): \Throwable {

		return $this->replayPage('bank/cashflow', $route, $method, \user\UserLib::getByEmail($email),
			['structure' => (string)$this->eStructure['id'], 'id' => (string)$eCashflow['id']],
			['financialYear' => (string)$this->getFinancialYear()['id']]
		);

	}

	/** La route rejouée par le membre, avec le droit `$accounting` sur la comptabilité. */
	private function replayRight(string $route, string $method, Cashflow $eCashflow, string $accounting): \Throwable {

		$this->setMembers(\user\UserLib::getByEmail(self::EMAIL_MEMBER), [$this->eStructure['id'] => $accounting]);

		try {
			return $this->replay($route, $method, $eCashflow, self::EMAIL_MEMBER);
		} finally {
			\structure\MemberLib::clearCache();
		}

	}

	private function getFails(\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [];
	}

	private function getMessages(\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->format(), 1) : [];
	}

}
?>
