<?php
namespace structure;

/**
 * Chaque fqn d'atelier écrit dans le code existe dans `reference\Production`.
 *
 * La liste des ateliers vit en base, mais des règles citent un atelier par son fqn : les ateliers qui ouvrent la
 * mercuriale, celui du tableau de bord du maraichage, la correspondance de l'import des aides. Un fqn retiré ou mal
 * écrit n'y lève rien, la règle cesse seulement de s'appliquer. Ce test compare donc le code à la table, qui fait foi :
 * un fqn absent se corrige dans le code, ou s'ajoute à la table par un script de `migration/`. Il lit la base, et
 * n'est donc pas une sentinelle (`framework/dev/test/CLAUDE.md`). La correspondance de l'import des aides se lit dans
 * `production/aid/test/Catalog.t.php` (`testImportProductions()`), le package des aides n'étant pas publié.
 *
 * Hors périmètre, parce qu'ils ne désignent pas un atelier : les mots homonymes de
 * `base/product/module/Category.e.php:19-27`, `commercialisation/quotation/lib/QuotationAlias.l.php:91-94`,
 * `accounting/thirdParty/lib/ThirdParty.l.php:908` et `community/forum/module/Board.e.php:14`, et les `$logo('…')` de
 * la galerie du design system (`main/design/ui/Design.u.php`), qui dessine des exemples. Ses `getImage('…')` restent
 * lus : ils chargent un fichier qui doit exister.
 *
 * Lancement : dev/test package=structure file=ProductionFqn
 */
class ProductionFqnTest extends \Test {

	// Les écritures du code qui citent un atelier par son fqn, chacune avec le motif qui en tire les littéraux.
	const PATTERNS = [
		'getProduction()' => '/->getProduction\(\'([^\']*)\'\)/',
		'ProductionUi::getImage()' => '/ProductionUi::getImage\(\'([^\']*)\'\)/',
		'Production::model()->whereFqn()' => '/Production::model\(\)[^;]*?->whereFqn\(\'([^\']*)\'\)/s',
		'$eProduction…[\'fqn\'], […]' => '/\$eProduction\w*\[\'fqn\'\], \[([^\]]*)\]/',
	];

	private array $fqns;

	public function init() {
		$this->fqns = Production::getAll();
	}

	public function testRows(): void {

		$this->assertTrue(count($this->fqns) > 0, 'referenceProduction est vide : jouer migration/2026-12-17-productions-reference.php');

		// Le semis ne passe pas par build() : le fqn d'une ligne entre tel quel dans un `<style>` et dans le chemin d'un logo.
		$invalid = array_filter($this->fqns, fn(string $fqn) => preg_match('/^[a-z0-9\-]+$/', $fqn) !== 1);
		$this->assertEquals([], array_values($invalid), 'fqn hors de la forme [a-z0-9-] dans referenceProduction : '.implode(', ', $invalid));

		$logos = array_filter($this->fqns, fn(string $fqn) => is_file(\Package::getPath('structure').'/static/image/logo/'.$fqn.'.svg') === FALSE);
		$this->assertEquals([], array_values($logos), 'ateliers sans base/structure/static/image/logo/<fqn>.svg : '.implode(', ', $logos));

	}

	public function testLists(): void {

		$cited = [];

		foreach(['description', 'startedAt', 'organic', 'area', 'areaGreenhouse', 'mechanisation', 'systemFarming'] as $option) {
			$cited['Production::getOptions(\''.$option.'\')'] = Production::getOptions($option);
		}

		$cited['series\VegetableDashboardLib::WORKSHOP'] = [\series\VegetableDashboardLib::WORKSHOP];

		$ePlant = new \plant\Plant(array_fill_keys(['usageVegetable', 'usageFruit', 'usageSmallFruit', 'usageFlower', 'usageAromatic', 'usageMushroom', 'usageField'], TRUE));
		$cited['plant\Plant::getProductions()'] = $ePlant->getProductions();

		$cited['plant\PlantSetting::PRODUCTIONS_VEGETABLE'] = \plant\PlantSetting::PRODUCTIONS_VEGETABLE;
		$cited['trial\TrialSetting::PLANT_PRODUCTIONS'] = \trial\TrialSetting::PLANT_PRODUCTIONS;

		$this->assertEquals([], $this->getUnknown($cited), 'fqn absents de referenceProduction');

	}

	public function testLiterals(): void {

		$cited = [];

		foreach(\dev\SentinelLib::getFiles('.php') as $relative => $path) {

			if(
				str_contains($relative, '/test/') or
				str_starts_with($relative, 'migration/') or
				str_contains($relative, '/migration/')
			) {
				continue;
			}

			$source = file_get_contents($path);

			foreach(self::PATTERNS as $name => $pattern) {

				if(preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) === 0) {
					continue;
				}

				foreach($matches[1] as [$literal, $offset]) {

					preg_match_all('/\'([^\']*)\'/', $name === '$eProduction…[\'fqn\'], […]' ? $literal : '\''.$literal.'\'', $values);

					$line = substr_count(substr($source, 0, $offset), "\n") + 1;
					$cited[$relative.':'.$line.' '.$name] = $values[1];

				}

			}

		}

		$this->assertTrue(count($cited) > 0, 'aucune citation trouvée : un motif de PATTERNS ne lit plus le code');
		$this->assertEquals([], $this->getUnknown($cited), 'fqn absents de referenceProduction');

	}

	/**
	 * @param array<string, string[]> $cited
	 * @return string[] Chaque citation dont un fqn manque à la table
	 */
	private function getUnknown(array $cited): array {

		$unknown = [];

		foreach($cited as $where => $fqns) {
			foreach(array_diff($fqns, $this->fqns) as $fqn) {
				$unknown[] = $where.' : '.$fqn;
			}
		}

		return $unknown;

	}

}
?>
