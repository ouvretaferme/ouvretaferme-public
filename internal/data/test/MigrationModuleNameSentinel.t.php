<?php
namespace data;

/**
 * Un script de migration se rejoue sur le code du jour : `data/upgrade` instancie tous les scripts et rappelle leur
 * `check()`, et une base de dev en retard rejoue leur `run()`. Une constante ou un `where*()` qu'un module engendré
 * (`.m.php`) déclarait à la date du script disparaît avec sa colonne quand un lot suivant retire la colonne du `.yml`,
 * et le script lève alors sur toutes les bases en retard (`Undefined constant`, le 2026-12-18).
 *
 * Sur les scripts des dossiers `migration/` et sur ceux qu'une ligne « Scripts : » d'un `migration/*.md` cite ailleurs,
 * aucun script ne nomme une constante ni un `where*()` qu'aucun module ne déclare plus : c'est le lot qui retire le nom
 * qui voit le rouge, et la valeur s'écrit en clair dans une constante du script, la colonne se lit ou s'écrit en SQL qui
 * la nomme.
 *
 * Un `where*()` se rattache au dernier `Xxx::model()` ou `new XxxModel()` écrit avant lui dans l'instruction ; sans eux,
 * la méthode doit exister dans au moins un modèle engendré. Dans une instruction qui joint un second modèle
 * (`->join(\pkg\Autre::model(), …)`), un `where*()` écrit après la jointure se rattache donc au modèle joint.
 *
 * Lancement : dev/test package=data file=MigrationModuleNameSentinel
 */
class MigrationModuleNameSentinelTest extends \dev\SentinelTest {

	public function testUnScriptNeNommePasUnNomRetire(): void {

		$found = [];

		foreach($this->getScripts() as $file => $path) {
			foreach($this->getBreaches(file_get_contents($path)) as $breach) {
				$found[] = $file.':'.$breach;
			}
		}

		$this->assertEquals([], $found, 'script de migration qui nomme une constante ou un where*() qu\'aucun module ne déclare plus, et qui lève donc sur une base en retard : écrire la valeur en clair dans une constante du script, et lire ou écrire la colonne en SQL qui la nomme : '.implode(' · ', $found));

	}

	public function testLeDetecteurSaitEchouer(): void {

		$script = '<?php'."\n".'return new class extends \data\UpgradeLib {'."\n".'	public function check(): bool { return %s; }'."\n".'	public function run(): void {}'."\n".'};'."\n";

		$this->assertEquals([], $this->getBreaches(sprintf($script, '\structure\Structure::model()->whereStatus(\structure\Structure::CLOSED)->exists()')), 'des noms déclarés passent');
		$this->assertEquals(['3 structure\Structure::RETIRED'], $this->getBreaches(sprintf($script, '\structure\Structure::RETIRED === \'retired\'')));
		$this->assertEquals(['3 structure\StructureModel::whereRetired()'], $this->getBreaches(sprintf($script, '\structure\Structure::model()->select(\'id\')->whereRetired(\'x\')->exists()')));
		$this->assertEquals(['3 structure\StructureModel::whereCustomer()'], $this->getBreaches(sprintf($script, 'new \structure\StructureModel()->whereCustomer(1)->exists()')), 'le where*() se rattache au modèle de l\'instruction');
		$this->assertEquals(['3 whereNeverDeclared()'], $this->getBreaches(sprintf($script, '$m->whereNeverDeclared(\'x\')->exists()')), 'sans modèle, le where*() doit exister quelque part');
		$this->assertEquals([], $this->getBreaches(sprintf($script, 'TRUE /* \structure\Structure::RETIRED */')), 'un commentaire ne compte pas');

	}

	/**
	 * Les scripts des dossiers `migration/`, et ceux que cite une ligne « Scripts : » d'un `migration/*.md`, suivis par git.
	 *
	 * @return array<string, string>
	 */
	private function getScripts(): array {

		$scripts = [];
		$files = \dev\SentinelLib::getFiles('.php');

		foreach($files as $file => $path) {
			if(
				str_contains('/'.dirname($file).'/', '/migration/') and
				preg_match('#^internal/migration/(lib|module|test)/#', $file) !== 1
			) {
				$scripts[$file] = $path;
			}
		}

		foreach(\dev\SentinelLib::getFiles('.md') as $file => $path) {

			if(str_starts_with($file, 'migration/') === FALSE) {
				continue;
			}

			preg_match_all('/^- Scripts : (.+)$/m', file_get_contents($path), $lines);

			foreach($lines[1] as $line) {
				preg_match_all('/`([^`]+\.php)`/', $line, $cited);
				foreach($cited[1] as $cite) {
					if(isset($files[$cite])) {
						$scripts[$cite] = $files[$cite];
					}
				}
			}

		}

		ksort($scripts);

		return $scripts;

	}

	/**
	 * `<ligne> <nom>` pour chaque constante ou `where*()` qu'un module ne déclare plus.
	 *
	 * @return string[]
	 */
	private function getBreaches(string $code): array {

		// Les commentaires deviennent des lignes vides : un nom cité en commentaire ne s'évalue pas.
		$stripped = '';

		foreach(token_get_all($code) as $token) {
			$stripped .= (is_array($token) and in_array($token[0], [T_COMMENT, T_DOC_COMMENT], TRUE)) ? str_repeat("\n", substr_count($token[1], "\n")) : (is_array($token) ? $token[1] : $token);
		}

		$breaches = [];

		preg_match_all('/\\\\?\b([a-z]\w*)\\\\([A-Z]\w*)::([A-Z][A-Z0-9_]*)\b(?!\s*\()/', $stripped, $constants, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

		foreach($constants as $constant) {

			$class = $constant[1][0].'\\'.$constant[2][0];
			$name = $constant[3][0];
			if(
				$this->isModule($class) and
				defined($class.'::'.$name) === FALSE
			) {
				$breaches[] = (substr_count($stripped, "\n", 0, $constant[0][1]) + 1).' '.$class.'::'.$name;
			}

		}

		preg_match_all('/->\s*(where[A-Z]\w*)\s*\(/', $stripped, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

		foreach($calls as $call) {

			$method = $call[1][0];
			$line = substr_count($stripped, "\n", 0, $call[0][1]) + 1;
			$class = $this->getStatementModule(substr($stripped, 0, $call[0][1]));

			if($class === NULL) {

				if($this->isDeclaredSomewhere($method) === FALSE) {
					$breaches[] = $line.' '.$method.'()';
				}

				continue;

			}

			if(method_exists($class.'Model', $method) === FALSE) {
				$breaches[] = $line.' '.$class.'Model::'.$method.'()';
			}

		}

		sort($breaches, SORT_NATURAL);

		return $breaches;

	}

	/**
	 * Le module du dernier `Xxx::model()` ou `new XxxModel()` écrit avant ce point dans l'instruction en cours, ou NULL.
	 */
	private function getStatementModule(string $before): ?string {

		$start = max(strrpos($before, ';') ?: 0, strrpos($before, '{') ?: 0, strrpos($before, '}') ?: 0);
		$statement = substr($before, $start);

		if(preg_match_all('/\\\\?\b([a-z]\w*)\\\\([A-Z]\w*?)(?:::model\(\)|Model\(\))/', $statement, $matches, PREG_SET_ORDER) === 0) {
			return NULL;
		}

		$match = end($matches);
		$class = $match[1].'\\'.$match[2];

		return $this->isModule($class) ? $class : NULL;

	}

	private function isDeclaredSomewhere(string $method): bool {

		if(method_exists(\ModuleModel::class, $method)) {
			return TRUE;
		}

		foreach(\dev\SentinelLib::getFiles('.m.php') as $path) {
			if(str_contains(file_get_contents($path), 'public function '.$method.'(')) {
				return TRUE;
			}
		}

		return FALSE;

	}

	/**
	 * Une classe est un module quand son package porte son `.m.php` engendré.
	 */
	private function isModule(string $class): bool {

		static $modules = [];

		if(array_key_exists($class, $modules) === FALSE) {
			[$package, $module] = explode('\\', $class);
			$modules[$class] = (isset(\Package::getList()[$package]) and is_file(\Package::getPath($package).'/module/'.$module.'.m.php'));
		}

		return $modules[$class];

	}

}
?>
