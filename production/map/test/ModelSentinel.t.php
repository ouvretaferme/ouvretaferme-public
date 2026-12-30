<?php
namespace map;

/**
 * Les bêtes du paysage vivent deux fois dans ce package, comme les modèles du socle des scènes dans le leur : le module qui les
 * construit (`model/<slug>.js`) et leur cuisson (`static/model/models.json` et `models.bin`), seule servie. Un module retouché sans
 * recuisson laisse l'ancienne bête à l'écran, sans erreur. Cette sentinelle rejoue sur leur paire ce que `scene\ModelSentinelTest`
 * tient sur la paire commune : l'empreinte de chaque module face à sa cuisson, la taille du binaire, le plafond de triangles de
 * chaque modèle et sa provenance.
 *
 * Aucune écriture, aucune base ouverte : elle ne lit que des fichiers.
 *
 * Lancement : dev/test package=map file=ModelSentinel
 */
class ModelSentinelTest extends \Test {

	/* Les plafonds de triangles d'une bête vue de près, et de son modèle de loin, que le paysage dessine par troupeaux (décidé le 2026-12-22) */
	const int NEAR = 900;
	const int FAR = 260;

	/* Le plafond de couleurs d'une plante vaut pour une bête, dessinée elle aussi à des dizaines d'exemplaires */
	const int COLORS = 4;

	/**
	 * Chaque bête, son plafond et sa mesure. Une mesure qui bouge se redéclare.
	 */
	const array MODELS = [
		'vache' => ['ceiling' => self::NEAR, 'triangles' => 892, 'colors' => 3],
		'vache.loin' => ['ceiling' => self::FAR, 'triangles' => 249, 'colors' => 3],
		'veau' => ['ceiling' => self::NEAR, 'triangles' => 876, 'colors' => 3],
		'veau.loin' => ['ceiling' => self::FAR, 'triangles' => 237, 'colors' => 3],
		'mouton' => ['ceiling' => self::NEAR, 'triangles' => 896, 'colors' => 3],
		'mouton.loin' => ['ceiling' => self::FAR, 'triangles' => 249, 'colors' => 3],
		'agneau' => ['ceiling' => self::NEAR, 'triangles' => 900, 'colors' => 3],
		'agneau.loin' => ['ceiling' => self::FAR, 'triangles' => 244, 'colors' => 3],
	];

	const string GESTURE = "le module fait foi, la cuisson se refait par `node base/scene/bake/bake.mjs production/map` et ses deux fichiers partent avec le module";

	private function getDirectory(): string {
		return LIME_DIRECTORY.'/production/map';
	}

	private function getIndex(): array {
		return json_decode(file_get_contents($this->getDirectory().'/static/model/models.json'), TRUE);
	}

	/**
	 * @return array<string, string> l'empreinte de chaque module, par slug
	 */
	private function getModules(): array {

		$modules = [];

		foreach(glob($this->getDirectory().'/model/*.js') as $path) {
			$modules[basename($path, '.js')] = sha1_file($path);
		}

		return $modules;

	}

	public function testEveryModuleIsBaked(): void {

		$modules = $this->getModules();
		$index = $this->getIndex();

		$this->assertTrue(count($modules) > 0, "la sentinelle ne trouve plus les modules de production/map/model : elle ne sait plus lire ce qu'elle compare");

		$missing = array_keys(array_diff_key($modules, $index['models']));
		$orphan = array_keys(array_diff_key($index['models'], $modules));

		$stale = [];
		foreach($index['models'] as $slug => $model) {
			if(isset($modules[$slug]) and $modules[$slug] !== $model['hash']) {
				$stale[] = $slug;
			}
		}

		$this->assertEquals([], $missing, "bêtes sans cuisson, ".self::GESTURE." : ".implode(', ', $missing));
		$this->assertEquals([], $orphan, "bêtes cuites dont le module n'existe plus, ".self::GESTURE." : ".implode(', ', $orphan));
		$this->assertEquals([], $stale, "bêtes retouchées depuis leur cuisson, ".self::GESTURE." : ".implode(', ', $stale));

		// Leurs modules se cuisent avec les pièces communes du socle des scènes
		$this->assertEquals(sha1_file(LIME_DIRECTORY.'/base/scene/model/helpers.js'), $index['helpers'], "base/scene/model/helpers.js a changé depuis la cuisson des bêtes, qui s'en sert : ".self::GESTURE);

	}

	public function testBinaryHoldsWhatTheIndexCounts(): void {

		$index = $this->getIndex();

		// Par sommet : trois Int16 de position et trois Int8 de normale ; puis trois octets sRGB par sommet coloré
		$this->assertEquals($index['vertices'] * 9 + $index['colors'] * 3, filesize($this->getDirectory().'/static/model/models.bin'), "le models.bin des bêtes n'a pas la taille que son models.json annonce, les deux fichiers ne viennent pas de la même cuisson : relancer `node base/scene/bake/bake.mjs production/map` et pousser les deux");

	}

	public function testEveryModelFitsItsBudget(): void {

		$measured = [];
		foreach($this->getIndex()['models'] as $slug => $model) {
			$measured[$slug] = $model['triangles'].' triangles, '.$model['colors'].' couleurs';
		}

		$declared = [];
		$over = [];
		foreach(self::MODELS as $slug => $model) {

			$declared[$slug] = $model['triangles'].' triangles, '.$model['colors'].' couleurs';

			if($model['triangles'] > $model['ceiling'] or $model['colors'] > self::COLORS) {
				$over[] = $slug.' ('.$declared[$slug].', pour '.$model['ceiling'].' et '.self::COLORS.')';
			}

		}

		$new = array_diff_assoc($measured, $declared);
		$stale = array_diff_assoc($declared, $measured);

		$this->assertEquals([], $new, "bêtes que MODELS ne déclare pas à cette mesure (les y déclarer avec leur plafond, la cuisson fait foi) : ".implode(', ', array_map(fn($slug) => $slug.' ('.$new[$slug].')', array_keys($new))));
		$this->assertEquals([], $stale, "déclarations de MODELS que la cuisson des bêtes ne mesure plus ainsi, à retirer ou à remettre à la mesure : ".implode(', ', array_map(fn($slug) => $slug.' ('.$stale[$slug].')', array_keys($stale))));
		$this->assertEquals([], $over, "bêtes au-dessus de leur plafond, à alléger dans Blender : ".implode(', ', $over));

	}

	public function testEveryModelComesFromBlender(): void {

		$handwritten = [];
		foreach(glob($this->getDirectory().'/model/*.js') as $path) {
			if(str_contains(file_get_contents($path), 'Généré par Blender') === FALSE) {
				$handwritten[] = basename($path, '.js');
			}
		}

		$this->assertEquals([], $handwritten, "bêtes écrites à la main alors qu'un modèle 3D se fait dans Blender et s'exporte par un script, qui écrit « Généré par Blender » en tête du module : ".implode(', ', $handwritten));

	}

}
?>
