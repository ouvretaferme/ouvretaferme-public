<?php
namespace pass;

/**
 * La comptabilité de la structure du décor, telle que la lit le verrou des abonnements (`OfferLib::getSaleLock()`) : ses
 * exercices et ses cahiers, écrits sans build() ni Lib quand l'écran qui les écrit n'est pas ce que le test juge. La
 * transaction de la méthode les défait.
 */
trait SaleLockFixture {

	protected function getYearCash(): array {
		return ['accountingType' => \financialYear\FinancialYear::CASH, 'accountingMode' => \financialYear\FinancialYear::ACCOUNTING];
	}

	protected function getYearAccrual(): array {
		return ['accountingType' => \financialYear\FinancialYear::ACCRUAL, 'accountingMode' => \financialYear\FinancialYear::ACCOUNTING];
	}

	/** Tous les exercices en trésorerie, et un cahier actif : aucun verrou. */
	protected function resetAccounting(): void {

		\cash\Register::model()->whereId('>', 0)->update(['status' => \cash\Register::INACTIVE]);

		$this->setAccounting(TRUE);
		$this->setYear(NULL, $this->getYearCash());
		$this->createRegister();

	}

	protected function setAccounting(bool $hasAccounting): void {
		\structure\Feature::model()->whereStructure($this->eStructure)->update(['hasAccounting' => $hasAccounting]);
		$this->forgetAccounting();
	}

	// L'exercice qui commence cette année-là, ou tous
	protected function setYear(?int $year, array $values): void {

		\financialYear\FinancialYear::model()
			->whereStartDate($year.'-01-01', if: $year !== NULL)
			->whereId('>', 0)
			->update($values);

		$this->forgetAccounting();

	}

	// Un cahier actif, de caisse, ou relié au partenaire de ce mode de règlement
	protected function createRegister(string $method = \payment\MethodLib::CASH, array $values = []): void {

		$eRegister = new \cash\Register([
			'paymentMethod' => \payment\MethodLib::getByFqn($this->eStructure, $method),
			'hasAccounts' => FALSE,
			'status' => \cash\Register::ACTIVE,
		] + $values);

		\cash\Register::model()->insert($eRegister);

		$this->forgetAccounting();

	}

	protected function disableRegisters(): void {
		\cash\Register::model()->whereId('>', 0)->update(['status' => \cash\Register::INACTIVE]);
		$this->forgetAccounting();
	}

	// Le verrou, ou aucun
	protected function setLock(?string $lock): void {
		$this->setYear(NULL, ($lock === NULL) ? $this->getYearCash() : $this->getYearAccrual());
	}

	// Ce que le processus garde des réglages, des exercices et du verrou, comme entre deux requêtes
	protected function forgetAccounting(): void {
		\structure\ConfigurationLib::forgetEverywhere();
	}

	// `$run` sans aucune base de structure ouverte, comme une page qui n'en ouvre pas, puis la connexion du test rendue
	protected function withoutConnection(\Closure $run): mixed {

		return \structure\StructureLib::keepConnection(function() use($run) {

			\structure\StructureLib::disconnectDatabase(array_diff_key(\Database::getPackages(), array_flip(\structure\StructureSetting::getPackages())));

			return $run();

		});

	}

}
?>
