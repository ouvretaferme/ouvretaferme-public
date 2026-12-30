<?php
namespace data;

/**
 * Après une passe entière de `data/upgrade`, plus aucun script ne se redit à jouer.
 *
 * `data/upgrade` rejoue tout script dont le `check()` redevient faux. Deux scripts qui veulent chacun une autre
 * valeur de la même donnée se défont donc à chaque mise en production : du 12 au 29 décembre 2026, l'un retirait le
 * compte de TVA du 6475 et l'autre l'y remettait.
 *
 * Le test joue la passe pour de vrai sur la base de dev, dans une transaction annulée. Un script déjà à jouer en dev
 * n'y change rien : il se joue dans la passe comme les autres, et seul compte ce qui reste à jouer après elle.
 *
 * Hors de la passe : un script qui change le schéma, dont l'instruction validerait la transaction, et un script qui
 * écrit ailleurs qu'en base. Leur désaccord ne se voit donc pas ici, ni celui qui demande une donnée que la base de
 * dev n'a pas. La porte du push le lance pour tout commit qui porte un script (`porteDesScriptsAccordes()`).
 *
 * Lancement : dev/test package=data file=UpgradeAgreement
 */
class UpgradeAgreementTest extends \dev\TransactionTest {

	// Ce que l'annulation de la transaction ne défait pas, en plus des formes de schéma : un fichier, une base de
	// structure, un script qui valide lui-même. Un `exec()` s'admet quand son texte commence par une écriture de lignes,
	// et le cache vit sous un préfixe propre au test (`TransactionTest`)
	const OUTSIDE = '/\bTRUNCATE\b|\bLOCK\s+TABLES\b|\bCOMMIT\b|\bSTART\s+TRANSACTION\b|\b(?:connectDatabase|runByStructures)\b|\bDriverLib::|\b(?:unlink|rename|file_put_contents|curl_exec|exec|shell_exec)\s*\(\s*(?!\'\s*(?:UPDATE|INSERT|DELETE)\b)/';

	private string $directory;

	public function testTheRepositoryScriptsAgree(): void {

		$scripts = $this->getTransactional(UpgradeLib::getScripts(UpgradeLib::getDirectories()));

		$this->assertTrue(count($scripts) > 10, 'la passe porte les scripts de données du dépôt, '.count($scripts).' lus');
		$this->assertAgreement([], $this->getDisagreements($scripts));

	}

	/**
	 * Le cas du 6475 : le plus ancien, joué, redevient à jouer dès que le plus récent passe.
	 */
	public function testTwoScriptsThatUndoEachOtherAreNamed(): void {

		$this->writeScript('2026-11-01-detache', 'detache');
		$this->writeScript('2026-11-02-relie', 'relie');

		$expected = ['2026-11-01-detache est à rejouer après une passe entière, qui a joué 2026-11-02-relie'];

		$this->setValue('detache');
		$this->assertAgreement($expected, $this->getDisagreements($this->getScripts()));

		// Le script récent déjà joué en dev : l'ancien y est à jouer, et la passe les joue tous les deux
		$this->setValue('relie');
		$this->assertAgreement(['2026-11-01-detache est à rejouer après une passe entière, qui a joué 2026-11-01-detache, 2026-11-02-relie'], $this->getDisagreements($this->getScripts()));

	}

	/**
	 * Une base de dev en retard a des scripts à jouer : ils ne sont pas un désaccord.
	 */
	public function testAScriptLeftToPlayInDevIsNoDisagreement(): void {

		$this->writeScript('2026-11-01-pose', 'pose');
		$this->setValue('ancien');

		$this->assertAgreement([], $this->getDisagreements($this->getScripts()));
		$this->assertEquals('pose', file_get_contents($this->directory.'/valeur'), 'la passe l\'a joué');

	}

	/**
	 * Un script qui attend sa date ne se joue pas, et reste à jouer après la passe sans que personne l'ait défait.
	 */
	public function testAScriptThatWaitsIsNoDisagreement(): void {

		$this->writeScript('2026-11-01-attend', 'attend', 'const NOT_BEFORE = \'2099-12-31 00:00\';');
		$this->writeScript('2026-11-02-pose', 'pose');
		$this->setValue('ancien');

		$this->assertAgreement([], $this->getDisagreements($this->getScripts()));
		$this->assertEquals('pose', file_get_contents($this->directory.'/valeur'), 'le suivant se joue quand même');

	}

	/**
	 * Un script qui lève n'arrête pas la passe : les suivants se jugent encore, et lui se nomme.
	 */
	public function testAScriptThatThrowsIsNamedAndTheOthersAreStillJudged(): void {

		file_put_contents($this->directory.'/2026-11-01-leve.php', '<?php
return new class extends \data\UpgradeLib {
	public function check(): bool { return FALSE; }
	public function run(): void { throw new \Exception(\'colonne absente\'); }
};
');
		$this->writeScript('2026-11-02-detache', 'detache');
		$this->writeScript('2026-11-03-relie', 'relie');
		$this->setValue('detache');

		$this->assertAgreement([
			'2026-11-01-leve ne se joue pas : colonne absente',
			'2026-11-02-detache est à rejouer après une passe entière, qui a joué 2026-11-03-relie',
		], $this->getDisagreements($this->getScripts()));

	}

	/**
	 * Joué ici, un script de schéma validerait la transaction du test et resterait dans la base de dev.
	 */
	public function testAScriptTheRollbackCannotUndoIsLeftOut(): void {

		foreach([
			'\user\User::model()->whereId(0)->delete();',
			'\data\SchemaLib::exec(\'UPDATE t SET c = 1\');',
			'\data\SchemaLib::exec(\'ALTER TABLE t ADD c int\');',
			'\data\SchemaLib::exec(\'TRUNCATE t\');',
			'new \ModuleAdministration(\'user\User\')->init();',
			'\storage\DriverLib::delete(\'a\');',
			'\structure\StructureLib::connectDatabase($eStructure);',
			'\data\SchemaLib::exec(\'UPDATE t SET c = 1; COMMIT\');',
			'unlink(\'a\');',
		] as $position => $run) {
			file_put_contents($this->directory.'/2026-11-0'.($position + 1).'-script.php', '<?php
return new class extends \data\UpgradeLib {
	public function check(): bool { return TRUE; }
	public function run(): void { '.$run.' }
};
');
		}

		$this->assertEquals(9, count($this->getScripts()));
		$this->assertEquals(['2026-11-01-script', '2026-11-02-script'], array_keys($this->getTransactional($this->getScripts())));

	}

	/**
	 * Les scripts dont l'annulation de la transaction défait tout ce qu'ils écrivent.
	 *
	 * @param array<string, UpgradeLib> $scripts
	 * @return array<string, UpgradeLib>
	 */
	private function getTransactional(array $scripts): array {

		return array_filter($scripts, function(UpgradeLib $script): bool {

			$source = file_get_contents(new \ReflectionClass($script)->getFileName());

			return (MigrationUpgradeSentinelTest::getSchemaForms($source) === [] and preg_match(self::OUTSIDE, $source) !== 1);

		});

	}

	/**
	 * Joue la passe et rend, une ligne par script, ce qui l'empêche de tenir : il est encore à jouer après elle, ou il
	 * a levé.
	 *
	 * @param array<string, UpgradeLib> $scripts
	 * @return list<string>
	 */
	private function getDisagreements(array $scripts): array {

		$disagreements = [];
		$played = [];

		foreach($scripts as $name => $script) {

			ob_start();

			try {

				$result = UpgradeLib::play([$name => $script], guarded: FALSE, environment: ENV_DEV);

				$played = [...$played, ...$result['played']];

				if($result['waiting'] !== NULL) {
					unset($scripts[$name]);
				}

			} catch(\Throwable $e) {

				$disagreements[] = $name.' ne se joue pas : '.$e->getMessage();
				unset($scripts[$name]);

			} finally {
				ob_end_clean();
			}

		}

		// Rien n'a bougé depuis la lecture qui les a tous dits joués
		if($played === []) {
			return $disagreements;
		}

		foreach($scripts as $name => $script) {

			if($script->check() === FALSE) {
				$disagreements[] = $name.' est à rejouer après une passe entière, qui a joué '.implode(', ', $played);
			}

		}

		return $disagreements;

	}

	private function assertAgreement(array $expected, array $disagreements): void {
		$this->assertEquals($expected, $disagreements, implode(' · ', $disagreements));
	}

	/**
	 * Un script qui veut sa valeur dans le même fichier que les autres, comme deux scripts la même colonne.
	 */
	private function writeScript(string $name, string $value, string $constant = ''): void {

		$file = var_export($this->directory.'/valeur', TRUE);

		file_put_contents($this->directory.'/'.$name.'.php', '<?php
return new class extends \data\UpgradeLib {
	'.$constant.'
	public function check(): bool { return file_get_contents('.$file.') === \''.$value.'\'; }
	public function run(): void { file_put_contents('.$file.', \''.$value.'\'); }
};
');

	}

	private function setValue(string $value): void {
		file_put_contents($this->directory.'/valeur', $value);
	}

	/**
	 * @return array<string, UpgradeLib>
	 */
	private function getScripts(): array {
		return UpgradeLib::getScripts([$this->directory]);
	}

	protected function getTransactionModel(): \ModuleModel {
		return \migration\History::model();
	}

	public function setUp(): void {

		$this->directory = tempnam(sys_get_temp_dir(), 'upgrade-');
		unlink($this->directory);
		mkdir($this->directory);

		parent::setUp();

	}

	public function tearDown(): void {

		parent::tearDown();

		array_map(unlink(...), glob($this->directory.'/*'));
		rmdir($this->directory);

	}

}
?>
