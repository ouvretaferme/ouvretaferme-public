<?php
namespace account;

/**
 * `eachRegime()` et `eachSwitch()` annoncent un assujettissement à la TVA à chaque scénario, et font échouer celui qui juge
 * sans que la structure le porte. Une boucle déclarée dans `RegimeLoopSentinel` ne le fait pas : elle échoue le jour où elle
 * n'en a plus besoin, pour que sa ligne parte.
 *
 * Chaque cas se joue sous le nom d'une vraie méthode de test, de son `setUp()` à son `tearDown()`, et ses échecs se lisent
 * au lieu de compter ici.
 *
 * Décor : F1, assujettie, avec un exercice ouvert.
 *
 * Lancement : dev/test package=account file=RegimeLoop
 */
class RegimeLoopTest extends AccountingTest {

	/** Une boucle que personne n'a déclarée, dans la même classe que celle qui l'est. */
	const UNDECLARED = 'testUneBoucleNeuve';

	public function testANewLoopThatDoesNotSetWhatItAnnouncesFails(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'eachRegime' => ['eachAccountingMode()', fn(AccountingTest $case) => $case->eachRegime(fn() => $case->assertPass())],
			'eachSwitch' => ['les deux régimes d\'imposition', fn(AccountingTest $case) => $case->eachSwitch(fn() => $case->assertPass())],
		] as $loop => [$other, $play]) {

			$messages = $this->getMessages(self::UNDECLARED, $play);

			$this->assertEquals(2, count($messages), $loop.' : F1 est assujettie, les deux scénarios non assujettis échouent');

			foreach($messages as $message) {
				foreach([$loop.'() de RegimeLoop.t.php:', 'scénario annoncé non assujetti', 'la base porte hasVat = true', 'applyRegime()', $other] as $text) {
					$this->assertTrue(str_contains($message, $text), $loop.' : le message dit « '.$text.' », '.$message);
				}
			}

		}

	}

	/** Le décor ne sert que le premier scénario : chacun des suivants pose le sien, ou se voit au passage d'après. */
	public function testALoopThatSetsOneSideOnlyFails(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'la non assujettie seulement' => [FALSE, ['scénario annoncé assujetti']],
			'l\'assujettie seulement' => [TRUE, ['scénario annoncé non assujetti', 'scénario annoncé non assujetti']],
		] as $name => [$hasVatWritten, $expected]) {

			$messages = $this->getMessages(self::UNDECLARED, fn(AccountingTest $case) => $case->eachRegime(function(string $accountingMode, bool $hasVat) use($case, $hasVatWritten) {

				if($hasVat === $hasVatWritten) {
					self::writeHasVat($case, $hasVat);
				}

				$case->assertPass();

			}));

			$this->assertEquals($expected, array_map(fn(string $message) => preg_replace('/^.*(scénario annoncé (non )?assujetti) .*$/s', '$1', $message), $messages), $name);

		}

		$messages = $this->getMessages(self::UNDECLARED, fn(AccountingTest $case) => $case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {
			self::writeHistory($case, $hasVat === FALSE);
			$case->assertPass();
		}));

		$this->assertEquals(2, count($messages), 'un historique qui dit le contraire de ce qui est annoncé ne pose rien');

		$messages = $this->getMessages(self::UNDECLARED, fn(AccountingTest $case) => $case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {
			self::writeHasVat($case, $hasVat);
			$case->assertPass();
			self::restart($case);
			$case->assertPass();
		}));

		$this->assertEquals(2, count($messages), 'le scénario pose, rend son décor, puis juge de nouveau sans reposer');

	}

	/** Un scénario qui n'a que des échecs garde les siens, celui qu'une exception arrête n'est pas jugé, et une boucle en joue une autre. */
	public function testAFailedStoppedOrNestedScenarioIsNotJudgedForAnother(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->assertEquals(array_fill(0, 4, 'un échec'), $this->getMessages(self::UNDECLARED, fn(AccountingTest $case) => $case->eachRegime(fn() => $case->assertFail('un échec'))), 'un échec n\'est pas une affirmation vraie');

		$this->assertEquals([], $this->getMessages(self::UNDECLARED, function(AccountingTest $case) {

			try {
				$case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {

					$case->assertPass();

					if($hasVat === FALSE) {
						throw new \Exception('un scénario arrêté');
					}

				});
			} catch(\Exception) {
				$case->assertPass();
			}

		}), 'un scénario arrêté par une exception');

		$this->assertEquals([], $this->getMessages(self::UNDECLARED, fn(AccountingTest $case) => $case->eachSwitch(function(string $taxSystemBefore, bool $hasVat) use($case) {

			$case->eachRegime(function(string $accountingMode, bool $hasVatInside) use($case) {
				self::writeHasVat($case, $hasVatInside);
				$case->assertPass();
			});

			self::writeHasVat($case, $hasVat);
			$case->assertPass();

		})), 'une boucle dans une boucle, chacune posant ce qu\'elle annonce');

		$messages = $this->getMessages(self::UNDECLARED, fn(AccountingTest $case) => $case->eachSwitch(function() use($case) {

			$case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {
				self::writeHasVat($case, $hasVat);
				$case->assertPass();
			});

			$case->assertPass();

		}));

		$this->assertEquals(2, count($messages), 'celle du dedans pose, celle du dehors non : ses deux scénarios assujettis échouent');

	}

	public function testALoopThatSetsWhatItAnnouncesPasses(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach($this->getSettingLoops() as $name => $play) {
			$this->assertEquals([], $this->getMessages(self::UNDECLARED, $play), $name);
		}

	}

	public function testADeclaredLoopPassesWhileItNeedsItsLine(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'aucun scénario ne pose' => fn(AccountingTest $case) => $case->eachRegime(fn() => $case->assertPass()),
			'la première boucle de la méthode pose, la seconde non' => function(AccountingTest $case) {
				$case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {
					self::writeHasVat($case, $hasVat);
					$case->assertPass();
				});
				$case->eachRegime(fn() => $case->assertPass());
			},
			'aucun scénario ne pose, et chacun rend son décor' => fn(AccountingTest $case) => $case->eachRegime(function() use($case) {
				$case->assertPass();
				self::restart($case);
			}),
		] as $name => $play) {
			$this->assertEquals([], $this->getMessages(self::getDeclaredMethod(), $play), $name);
		}

		$this->assertEquals(['un décor absent'], $this->getMessages(self::getDeclaredMethod(), fn(AccountingTest $case) => $case->assertFail('un décor absent')), 'le cas s\'est arrêté avant sa boucle : son échec seul se lit');

	}

	public function testADeclaredLoopThatNoLongerNeedsItsLineFails(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach($this->getSettingLoops() + [
			'par eachAccountingMode()' => fn(AccountingTest $case) => $case->eachAccountingMode(fn() => $case->assertPass()),
			'sans boucle' => fn(AccountingTest $case) => $case->assertPass(),
		] as $name => $play) {

			$messages = $this->getMessages(self::getDeclaredMethod(), $play);

			$this->assertEquals(1, count($messages), $name.' : un échec, à la fin du cas');

			foreach([self::getDeclaredMethod().'()', 'retirer sa ligne de RegimeLoopSentinelTest::DECLARED'] as $text) {
				$this->assertTrue(str_contains($messages[0] ?? '', $text), $name.' : le message dit « '.$text.' », '.($messages[0] ?? 'aucun échec'));
			}

		}

		$withoutLoop = fn(AccountingTest $case) => $case->assertPass();

		foreach([
			'après un cas qui avait besoin de la sienne' => [1, fn(AccountingTest $case) => $case->eachRegime(fn() => $case->assertPass())],
			'après un cas qui a échoué' => [2, fn(AccountingTest $case) => $case->assertFail('un décor absent')],
		] as $name => [$expected, $before]) {
			$this->assertEquals($expected, count($this->getMessages(self::getDeclaredMethod(), $before, $withoutLoop)), $name);
		}

	}

	/** Les boucles dont aucun scénario ne juge sous une étiquette fausse. */
	private function getSettingLoops(): array {

		return [
			'par applyRegime()' => fn(AccountingTest $case) => $case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {
				$case->applyRegime(clone \financialYear\FinancialYearLib::getCurrentOpenFinancialYear(), $accountingMode, $hasVat);
				$case->assertPass();
			}),
			'par une écriture directe' => fn(AccountingTest $case) => $case->eachSwitch(function(string $taxSystemBefore, bool $hasVat) use($case) {
				self::writeHasVat($case, $hasVat);
				$case->assertPass();
			}),
			'par un historique' => fn(AccountingTest $case) => $case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {
				self::writeHistory($case, $hasVat);
				$case->assertPass();
			}),
			'en mémoire seulement' => fn(AccountingTest $case) => $case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {
				$case->eStructure->conf()['hasVat'] = $hasVat;
				$case->assertPass();
			}),
			'par une écriture que tearDown() défait dans le scénario' => fn(AccountingTest $case) => $case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {
				self::writeHasVat($case, $hasVat);
				$case->assertPass();
				self::restart($case);
			}),
			'rendue sans rien juger sur la non assujettie' => fn(AccountingTest $case) => $case->eachRegime(function(string $accountingMode, bool $hasVat) use($case) {

				if($hasVat === FALSE) {
					return;
				}

				$case->assertPass();

			}),
		];

	}

	/** Les messages des échecs de $plays, chacun un cas joué sous le nom de $method, à la suite dans la même classe. */
	private function getMessages(string $method, \Closure ...$plays): array {

		$class = self::getDeclaredClass();

		$case = new $class();
		$case->eStructure = $this->eStructure;
		$case->setTestMethod($method);

		$this->tearDown();

		try {

			foreach($plays as $play) {

				try {
					self::callAccounting($case, 'setUp');
					$play($case);
				} finally {
					self::callAccounting($case, 'tearDown');
				}

			}

		} finally {
			$this->setUp();
		}

		return array_column($case->getFailures(), 'message');

	}

	/** Ce que fait un scénario qui rejoue plusieurs cas sur un décor neuf. */
	private static function restart(AccountingTest $case): void {
		self::callAccounting($case, 'tearDown');
		self::callAccounting($case, 'setUp');
	}

	/** Le décor propre à la classe empruntée n'a rien à faire ici : seule la part d'AccountingTest se joue. */
	private static function callAccounting(AccountingTest $case, string $method): void {
		new \ReflectionMethod(AccountingTest::class, $method)->invoke($case);
	}

	private function requireDecor(): bool {

		return (
			$this->assertDecorPresent($this->eStructure->conf()['hasVat'] === TRUE and \financialYear\FinancialYearLib::getCurrentOpenFinancialYear()->notEmpty(), 'F1 assujettie avec un exercice ouvert') and
			$this->assertDecorPresent(RegimeLoopSentinelTest::DECLARED !== [], 'une boucle déclarée dans RegimeLoopSentinel : sans aucune, la liste et ce qui la lit se retirent')
		);

	}

	/** @return class-string<AccountingTest> */
	private static function getDeclaredClass(): string {

		$file = strtok(array_key_first(RegimeLoopSentinelTest::DECLARED), ':');

		return basename(dirname($file, 2)).'\\'.basename($file, '.t.php').'Test';

	}

	private static function getDeclaredMethod(): string {
		return substr(strrchr(array_key_first(RegimeLoopSentinelTest::DECLARED), ':'), 1);
	}

	/** L'écriture directe que des tests font encore, sans applyRegime(). */
	private static function writeHasVat(AccountingTest $case, bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($case->eStructure)
			->update(['hasVat' => $hasVat]);

	}

	private static function writeHistory(AccountingTest $case, bool $hasVat): void {

		\structure\ConfigurationHistory::model()
			->whereStructure($case->eStructure)
			->whereField('hasVat')
			->delete();

		$eConfigurationHistory = new \structure\ConfigurationHistory([
			'structure' => $case->eStructure,
			'field' => 'hasVat',
			'value' => ['hasVat' => $hasVat],
			'effectiveAt' => '2020-01-01',
		]);

		// Hors build() : aucun formulaire ne pose cette ligne, que `ConfigurationHistoryLib` écrit au changement d'un réglage
		\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

	}

}
?>
