<?php
namespace scene;

/**
 * Un modèle 3D vit deux fois dans ce package : le module qui le construit (`model/<slug>.js`) et sa
 * cuisson (`static/model/models.json` et `models.bin`), seule servie. Rien ne relie les deux à
 * l'exécution : un module retouché sans recuisson laisse l'ancien modèle à l'écran, sans erreur.
 * Cette sentinelle compare l'empreinte de chaque module à celle que la cuisson a relevée, et tient
 * le plafond de triangles et de couleurs que chaque modèle paie multiplié par le nombre de pieds.
 *
 * Aucune écriture, aucune base ouverte : elle lit des fichiers du package, et lance node
 * pour mesurer ce que les modèles laissent percer (`FacingTest`).
 *
 * Lancement : dev/test package=scene file=ModelSentinel
 */
class ModelSentinelTest extends \Test {

	const int TRIANGLES = 300;
	const int COLORS = 4;

	/**
	 * Les modèles au-dessus d'un plafond, avec leur mesure et leur raison. Une mesure qui bouge,
	 * dans un sens ou dans l'autre, se redéclare.
	 */
	const array OVER = [
		'courgette.fruits' => ['triangles' => 492, 'colors' => 4, 'reason' => "le pied de courgette et ses trois fruits en un seul modèle, variante retenue le 2026-10-08 ; 420 triangles avant les feuilles découpées sur leur pétiole creux, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'paysan' => ['triangles' => 296, 'colors' => 5, 'reason' => "cinq couleurs pour un personnage dessiné à quelques exemplaires et non par milliers comme une plante : la peau, la tenue, la salopette, les bottes et la coiffe se lisent chacune de loin ; un personnage n'a pas le plafond des couleurs (2026-10-10)"],
		'paysan.houe' => ['triangles' => 314, 'colors' => 6, 'reason' => "le paysan à cinq couleurs et sa houe, dont le fer en tôle ajoute la sixième ; un personnage n'a pas le plafond des couleurs, et ses 314 triangles tiennent le sien, 2 000 (2026-10-10)"],
		'paysan.fourche' => ['triangles' => 280, 'colors' => 5, 'reason' => "cinq couleurs : la peau, la tenue, la casquette, le bois sombre de la salopette, des bottes et du manche, la tôle des dents de la fourche ; un personnage n'a pas le plafond des couleurs (2026-10-10)"],
		'paysan.casquette' => ['triangles' => 256, 'colors' => 5, 'reason' => "cinq couleurs aux mêmes places que le paysan, la casquette à la place du chapeau : la peau, la tenue, la salopette, les bottes et la casquette ; un personnage n'a pas le plafond des couleurs (2026-10-10)"],
		'brouette' => ['triangles' => 152, 'colors' => 5, 'reason' => "la brouette que pousse un paysan, dessinée à un exemplaire par paysan et non par milliers comme une plante : la caisse, son bord, la roue, le pneu et les bras se lisent chacun"],
		'paysan-a' => ['triangles' => 1786, 'colors' => 19, 'reason' => "paysan anonyme sur le personnage en os, dessiné à quelques exemplaires et non par milliers comme une plante : chaque vêtement, la peau, les cheveux et l'outil portent leur couleur ; un personnage a son propre plafond, 2 000 triangles, et pas celui des couleurs (2026-10-10) ; 1 770 triangles avant la manche longue fermée au poignet (2026-12-25), 1 734 avant les semelles et le bas fermé dans la chaussure (2026-12-23)"],
		'paysan-b' => ['triangles' => 1636, 'colors' => 16, 'reason' => "paysan anonyme sur le personnage en os, dessiné à quelques exemplaires et non par milliers comme une plante : chaque vêtement, la peau, les cheveux et l'outil portent leur couleur ; un personnage a son propre plafond, 2 000 triangles, et pas celui des couleurs (2026-10-10) ; 1 616 triangles avant les semelles et le bas fermé dans la chaussure (2026-12-23)"],
		'paysan-c' => ['triangles' => 1736, 'colors' => 19, 'reason' => "paysan anonyme sur le personnage en os, dessiné à quelques exemplaires et non par milliers comme une plante : chaque vêtement, la peau, les cheveux et l'outil portent leur couleur ; un personnage a son propre plafond, 2 000 triangles, et pas celui des couleurs (2026-10-10) ; 1 720 triangles avant la manche longue fermée au poignet (2026-12-25), 1 700 avant les semelles et le bas fermé dans la chaussure (2026-12-23)"],
		'paysan-d' => ['triangles' => 1760, 'colors' => 15, 'reason' => "paysan anonyme sur le personnage en os, dessiné à quelques exemplaires et non par milliers comme une plante : chaque vêtement, la peau et les cheveux portent leur couleur, sans outil en main ; un personnage a son propre plafond, 2 000 triangles, et pas celui des couleurs (2026-10-10) ; 1 744 triangles avant la manche longue fermée au poignet (2026-12-25), 1 694 avant les semelles et le bas fermé dans la chaussure (2026-12-23)"],
		'paysan-e' => ['triangles' => 1791, 'colors' => 23, 'reason' => "paysan anonyme sur le personnage en os, dessiné à quelques exemplaires et non par milliers comme une plante : chaque vêtement, la peau et les cheveux portent leur couleur, sans outil en main ; un personnage a son propre plafond, 2 000 triangles, et pas celui des couleurs (2026-10-10) ; 1 775 triangles avant la manche longue fermée au poignet (2026-12-25), 1 755 avant les semelles et le bas fermé dans la chaussure (2026-12-23)"],
		'paysan-f' => ['triangles' => 1692, 'colors' => 18, 'reason' => "paysan anonyme sur le personnage en os, dessiné à quelques exemplaires et non par milliers comme une plante : chaque vêtement, la peau et les cheveux portent leur couleur, sans outil en main ; un personnage a son propre plafond, 2 000 triangles, et pas celui des couleurs (2026-10-10) ; 1 672 triangles avant les semelles et le bas fermé dans la chaussure (2026-12-23)"],
		'abri' => ['triangles' => 240, 'colors' => 6, 'reason' => "six couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'arbre' => ['triangles' => 364, 'colors' => 4, 'reason' => "un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10)"],
		'bureau' => ['triangles' => 568, 'colors' => 6, 'reason' => "six couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'caisses' => ['triangles' => 234, 'colors' => 5, 'reason' => "cinq couleurs ; un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10)"],
		'tracteur' => ['triangles' => 549, 'colors' => 4, 'reason' => "un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10) ; 367 triangles avant les crampons des roues arrière, la jante creuse et la cabine vitrée, les dessous toujours fermés pour la caméra basse du bourg (2026-12-22)"],
		'utilitaire' => ['triangles' => 460, 'colors' => 4, 'reason' => "un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10) ; 308 triangles avant les phares cernés, les passages de roue et les portes arrière séparées, les flancs intérieurs des roues toujours fermés pour la caméra basse du bourg (2026-12-22)"],
		'pick-up' => ['triangles' => 438, 'colors' => 4, 'reason' => "un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10) ; 300 triangles avant la benne nervurée, le hayon et les passages de roue (2026-12-22)"],
		'camion' => ['triangles' => 490, 'colors' => 4, 'reason' => "un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10) ; 332 triangles avant la cabine détachée de la caisse et les roues arrière jumelées, le revers des jantes toujours fermé pour la caméra basse du bourg (2026-12-22)"],
		'cuve' => ['triangles' => 230, 'colors' => 5, 'reason' => "cinq couleurs ; un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10)"],
		'fruitier' => ['triangles' => 361, 'colors' => 3, 'reason' => "un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10) ; 266 triangles avant la couronne de six masses, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'fruitier.or' => ['triangles' => 441, 'colors' => 4, 'reason' => "l'arbre de fruitier et ses fruits dorés ; un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10) ; 298 triangles avant la couronne de six masses, plafond de la refonte des modèles peu ressemblants, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'fruitier.rouge' => ['triangles' => 441, 'colors' => 4, 'reason' => "l'arbre de fruitier et ses fruits rouges ; un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10) ; 298 triangles avant la couronne de six masses, plafond de la refonte des modèles peu ressemblants, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'hangar' => ['triangles' => 592, 'colors' => 6, 'reason' => "six couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'bergerie' => ['triangles' => 668, 'colors' => 5, 'reason' => "cinq couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'chambre-froide' => ['triangles' => 386, 'colors' => 6, 'reason' => "six couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'garage' => ['triangles' => 284, 'colors' => 6, 'reason' => "six couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'fenil' => ['triangles' => 1120, 'colors' => 6, 'reason' => "six couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'hangar-solaire' => ['triangles' => 686, 'colors' => 5, 'reason' => "cinq couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'laverie' => ['triangles' => 1090, 'colors' => 6, 'reason' => "six couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'magasin' => ['triangles' => 1122, 'colors' => 6, 'reason' => "six couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'poulailler-mobile' => ['triangles' => 692, 'colors' => 5, 'reason' => "cinq couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'sechoir' => ['triangles' => 414, 'colors' => 4, 'reason' => "un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'stabulation' => ['triangles' => 836, 'colors' => 5, 'reason' => "cinq couleurs ; un bâtiment du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un bâtiment, 1 500 triangles (2026-10-10)"],
		'mare' => ['triangles' => 326, 'colors' => 6, 'reason' => "six couleurs ; un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10)"],
		'bassin-bache' => ['triangles' => 444, 'colors' => 4, 'reason' => "un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10)"],
		'poche-eau' => ['triangles' => 578, 'colors' => 4, 'reason' => "quatre couleurs ; un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10)"],
		'puits' => ['triangles' => 377, 'colors' => 4, 'reason' => "un objet du décor, posé à quelques exemplaires et non par milliers comme une plante, sous le plafond d'un objet, 900 triangles (2026-10-10)"],
		'herisson' => ['triangles' => 394, 'colors' => 4, 'reason' => "un animal de la scène, dessiné à un ou deux exemplaires et non par milliers comme une plante ; 298 triangles avant les six rangs de piquants pleins (2026-12-22)"],
		'merle' => ['triangles' => 346, 'colors' => 4, 'reason' => "un animal de la scène, dessiné à un ou deux exemplaires et non par milliers comme une plante ; 295 triangles avant l'aile pliée et le bec à deux mandibules (2026-12-22)"],
		'merle.vol' => ['triangles' => 340, 'colors' => 3, 'reason' => "un animal de la scène, dessiné à un ou deux exemplaires et non par milliers comme une plante ; 293 triangles avant les huit rémiges de l'aile (2026-12-22)"],
		'rouge-gorge' => ['triangles' => 356, 'colors' => 4, 'reason' => "un animal de la scène, dessiné à un ou deux exemplaires et non par milliers comme une plante ; 292 triangles avant le plastron arrondi et l'aile à deux filets (2026-12-22)"],
		'rouge-gorge.vol' => ['triangles' => 354, 'colors' => 4, 'reason' => "un animal de la scène, dessiné à un ou deux exemplaires et non par milliers comme une plante ; 288 triangles avant l'aile attachée au flanc et ses six rémiges (2026-12-22)"],
		'hirondelle' => ['triangles' => 420, 'colors' => 3, 'reason' => "un animal du plan et du bourg, dessiné à trois exemplaires et non par milliers comme une plante (2026-12-26)"],
		'poule' => ['triangles' => 756, 'colors' => 4, 'reason' => "un animal du plan et du bourg, dessiné à vingt exemplaires au plus et non par milliers comme une plante (2026-12-27)"],
		'abricot' => ['triangles' => 432, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; 300 triangles avant les bras étalés et les feuilles en cœur, plafond de la refonte des modèles peu ressemblants, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'mirabelle' => ['triangles' => 446, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; 300 triangles avant la fourche basse et la couronne de petites masses, plafond de la refonte des modèles peu ressemblants, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'noix' => ['triangles' => 426, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; 300 triangles avant le dôme large et les feuilles composées retombantes, plafond de la refonte des modèles peu ressemblants, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'cerise' => ['triangles' => 344, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; 300 triangles avant les charpentières en candélabre et la frange de feuilles pendantes, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'coing' => ['triangles' => 368, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; 300 triangles avant les deux pieds tordus et les touffes séparées de larges feuilles, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'figue' => ['triangles' => 353, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; 299 triangles avant la cépée de quatre troncs et les feuilles à cinq lobes, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'peche' => ['triangles' => 318, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; 298 triangles avant le gobelet à quatre charpentières et le rideau de feuilles étroites, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'poire' => ['triangles' => 377, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; 300 triangles avant la flamme de masses en tuiles autour de son axe, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'agrume' => ['triangles' => 375, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; une boule de douze masses que ses feuilles gardées l'hiver bordent, un seul module pour six agrumes ; sous le mirabellier déclaré (446), accordé sous mandat du chef de projet le 2026-12-28"],
		'grenade' => ['triangles' => 427, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; ses tiges, leurs rameaux et ses bourgeons en entonnoir, que la floraison rougit ; sous le mirabellier déclaré (446), accordé sous mandat du chef de projet le 2026-12-28"],
		'kaki' => ['triangles' => 431, 'colors' => 4, 'reason' => "un arbre fruitier, planté à quelques pieds par verger et non par milliers comme une plante de rang ; son bois va jusqu'au bord du houppier, où il porte les fruits une fois les feuilles tombées ; sous le mirabellier déclaré (446), accordé sous mandat du chef de projet le 2026-12-28"],
		'kiwi' => ['triangles' => 312, 'colors' => 4, 'reason' => "une liane sur son T, plantée à quelques pieds par rang ; 298 triangles avant le toit de feuilles en cœur et les cannes qui tiennent les fruits, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'vigne' => ['triangles' => 304, 'colors' => 4, 'reason' => "un cep palissé, planté à quelques pieds par rang ; 294 triangles avant le cep coudé et le rideau de feuilles à cinq lobes, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'cassis' => ['triangles' => 423, 'colors' => 4, 'reason' => "un arbuste, planté à quelques pieds par rang ; 284 triangles avant les tiges nues au pied et les feuilles trilobées qui le séparent de la vigne, plafond de la refonte des modèles peu ressemblants, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'cardon' => ['triangles' => 411, 'colors' => 3, 'reason' => "279 triangles avant les feuilles d'un mètre découpées en segments pointus qui le séparent de la sauge, plafond de la refonte des modèles peu ressemblants, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21 ; une emprise d'un mètre plante peu de pieds au rang"],
		'roquette' => ['triangles' => 391, 'colors' => 3, 'reason' => "270 triangles avant les feuilles lyrées à lobes rangés le long de la nervure, plafond de la refonte des modèles peu ressemblants, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
		'courgette' => ['triangles' => 318, 'colors' => 3, 'reason' => "297 triangles avant les feuilles découpées sur leur pétiole creux, plafond de la refonte, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21 ; une emprise d'un mètre plante peu de pieds au rang"],
		'dahlia' => ['triangles' => 346, 'colors' => 4, 'reason' => "232 triangles avant les deux couronnes de pétales pointus et le cœur qui le séparent du zinnia, plafond de la refonte des modèles peu ressemblants, les triangles de l'ancien module et la moitié en plus, validée le 2026-12-21"],
	];

	/**
	 * Les modules écrits à la main avant que tout modèle se fasse dans Blender (décidé le
	 * 2026-10-12, skill `3d`, « L'outil : Blender »). La liste ne fait que descendre : un module refait
	 * dans Blender en sort, et un module neuf écrit à la main n'y entre pas. L'enveloppe d'un module de
	 * Blender n'y figure pas : elle ne modèle rien, et isWrapper() le constate.
	 */
	const array HANDWRITTEN = [
		'arbre', 'arbre.sapin', 'bureau', 'paysan', 'paysan.casquette', 'paysan.fourche', 'paysan.houe',
	];

	/**
	 * Les modèles que les scènes peignent d'une seule face, laissés troués, avec leur raison.
	 */
	const array PIERCED = [
		'engrais-vert' => "aucune scène ne le pose : l'entrée engrais-vert du catalogue cite couvert, et ce module attend son retrait (UNUSED de CatalogSentinel)",
	];

	private function getDirectory(): string {
		return LIME_DIRECTORY.'/base/scene';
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

	/**
	 * Le module d'un modèle cuit : lui-même, ou celui d'une forme <slug>@<graine>
	 */
	private function getModule(string $slug): string {

		return explode('@', $slug)[0];

	}

	public function testEveryModuleIsBaked(): void {

		$modules = $this->getModules();
		$index = $this->getIndex();

		$this->assertTrue(count($modules) > 100, "la sentinelle ne trouve plus les modules de base/scene/model : elle ne sait plus lire ce qu'elle compare");

		$helpers = $modules['helpers'];
		unset($modules['helpers']);

		$missing = array_keys(array_diff_key($modules, $index['models']));

		// Une forme (<slug>@<graine>, cuite d'après GRAINES) répond de son module : même empreinte, et elle meurt avec lui
		$orphan = [];
		$stale = [];
		foreach($index['models'] as $slug => $model) {
			$module = $this->getModule($slug);
			if(isset($modules[$module]) === FALSE) {
				$orphan[] = $slug;
			} else if($modules[$module] !== $model['hash']) {
				$stale[] = $slug;
			}
		}

		// Le décor lit forms sur chaque modèle qu'il pose, et n'en pose que ce que la liste annonce
		$formless = [];
		$unlisted = [];
		foreach($index['models'] as $slug => $model) {
			if(str_contains($slug, '@')) {
				[$parent, $graine] = explode('@', $slug);
				if(in_array((int)$graine, $index['models'][$parent]['forms'] ?? [], TRUE) === FALSE) {
					$unlisted[] = $slug;
				}
			} else if(isset($model['forms']) === FALSE) {
				$formless[] = $slug.' (sans liste forms)';
			} else {
				foreach($model['forms'] as $graine) {
					if(isset($index['models'][$slug.'@'.$graine]) === FALSE) {
						$formless[] = $slug.'@'.$graine;
					}
				}
			}
		}

		$gesture = "le module fait foi, la cuisson se refait par `node base/scene/bake/bake.mjs` et ses deux fichiers partent avec le module";

		$this->assertEquals([], $missing, "modules sans cuisson, ".$gesture." : ".implode(', ', $missing));
		$this->assertEquals([], $orphan, "modèles cuits dont le module n'existe plus, ".$gesture." : ".implode(', ', $orphan));
		$this->assertEquals([], $stale, "modules retouchés depuis leur cuisson, ".$gesture." : ".implode(', ', $stale));
		$this->assertEquals([], $formless, "formes annoncées par leur modèle et absentes de la cuisson, ".$gesture." : ".implode(', ', $formless));
		$this->assertEquals([], $unlisted, "formes cuites que leur modèle n'annonce pas dans forms, ".$gesture." : ".implode(', ', $unlisted));
		$this->assertEquals($helpers, $index['helpers'], "model/helpers.js a changé depuis la cuisson, et tous les modules s'en servent : ".$gesture);

	}

	public function testBinaryHoldsWhatTheIndexCounts(): void {

		$index = $this->getIndex();

		// Par sommet : trois Int16 de position et trois Int8 de normale ; puis trois octets sRGB par sommet coloré
		$this->assertEquals($index['vertices'] * 9 + $index['colors'] * 3, filesize($this->getDirectory().'/static/model/models.bin'), "models.bin n'a pas la taille que models.json annonce, les deux fichiers ne viennent pas de la même cuisson : relancer `node base/scene/bake/bake.mjs` et pousser les deux");

	}

	public function testEveryModelFitsItsBudget(): void {

		$over = [];
		foreach($this->getIndex()['models'] as $slug => $model) {
			if($model['triangles'] > self::TRIANGLES or $model['colors'] > self::COLORS) {
				$over[$slug] = $model['triangles'].' triangles, '.$model['colors'].' couleurs';
			}
		}

		// Une forme a les triangles et les couleurs de son module, et la déclaration de celui-ci la couvre
		$declared = [];
		foreach(array_keys($this->getIndex()['models']) as $slug) {
			$measure = self::OVER[$this->getModule($slug)] ?? NULL;
			if($measure !== NULL) {
				$declared[$slug] = $measure['triangles'].' triangles, '.$measure['colors'].' couleurs';
			}
		}

		$new = array_diff_assoc($over, $declared);
		$stale = array_diff_assoc($declared, $over);

		$this->assertEquals([], $new, "modèles au-dessus de ".self::TRIANGLES." triangles ou de ".self::COLORS." couleurs sans déclaration à cette mesure (alléger le module, ou le déclarer dans OVER avec sa raison) : ".implode(', ', array_map(fn($slug) => $slug.' ('.$new[$slug].')', array_keys($new))));
		$this->assertEquals([], $stale, "déclarations de OVER que la cuisson ne mesure plus ainsi, à retirer ou à remettre à la mesure : ".implode(', ', array_map(fn($slug) => $slug.' ('.$stale[$slug].')', array_keys($stale))));

	}

	/**
	 * Une variante légère (`<module>.leger`) se plante à la place de son module quand une scène manque de triangles
	 * (crop.models(), `light`) : rien d'autre que ses triangles ne doit changer à l'écran. La même emprise, la même
	 * hauteur, la même boite au dixième de millimètre près et les mêmes pièces gardent la taille, le pas, le rang, le
	 * vent et les fruits que la scène a calculés sur le module ; la moitié de ses triangles au plus fait qu'elle vaut
	 * la place qu'elle prend dans la cuisson.
	 */
	public function testEveryLightVariantStandsInForItsModule(): void {

		$models = $this->getIndex()['models'];
		$lights = array_filter(array_keys($models), fn($slug) => str_ends_with($slug, '.leger'));

		$this->assertTrue(count($lights) > 0, "la sentinelle ne trouve aucune variante légère dans la cuisson : elle ne sait plus lire ce qu'elle compare");

		$parts = fn(array $model) => array_map(fn($part) => [$part['color'], $part['sway'], $part['name'] ?? NULL], $model['parts']);

		$orphan = [];
		$apart = [];
		$heavy = [];

		foreach($lights as $slug) {

			$module = substr($slug, 0, -strlen('.leger'));
			$full = $models[$module] ?? NULL;

			if($full === NULL) {
				$orphan[] = $slug;
				continue;
			}

			$gap = 0.0;
			foreach([0, 1] as $corner) {
				foreach([0, 1, 2] as $axis) {
					$gap = max($gap, abs($full['box'][$corner][$axis] - $models[$slug]['box'][$corner][$axis]));
				}
			}

			if(
				$full['d'] !== $models[$slug]['d'] or
				$full['h'] !== $models[$slug]['h'] or
				$full['aligned'] !== $models[$slug]['aligned'] or
				$gap > 0.0001 or
				$parts($full) !== $parts($models[$slug])
			) {
				$apart[] = $slug;
			}

			if($models[$slug]['triangles'] * 2 > $full['triangles']) {
				$heavy[] = $slug.' ('.$models[$slug]['triangles'].' triangles pour '.$full['triangles'].')';
			}

		}

		$this->assertEquals([], $orphan, "variantes légères cuites sans le module qu'elles remplacent, crop.models() ne les planterait jamais (renommer la variante au nom de son module suivi de .leger, ou la retirer de model/ et recuire) : ".implode(', ', $orphan));
		$this->assertEquals([], $apart, "variantes légères qui ne gardent pas l'emprise, la hauteur, l'alignement, la boite ou les pièces (couleur, vent, nom) de leur module, et que la scène déformerait en les plantant à sa place (reprendre la variante dans Blender sur la boite et les pièces de son module, puis recuire par `node base/scene/bake/bake.mjs`) : ".implode(', ', $apart));
		$this->assertEquals([], $heavy, "variantes légères au-dessus de la moitié des triangles de leur module, qui coutent leur place dans la cuisson sans libérer assez de plants (l'alléger encore dans Blender, ou la retirer pour que le module reste plein) : ".implode(', ', $heavy));

	}

	/**
	 * Une enveloppe rappelle le build() d'un module voisin fait dans Blender, avec des options nommées (la couleur des
	 * fruits) et la graine reçue. Sa forme entière est imposée : un nombre, un tableau, un appel à THREE ou une instruction de
	 * plus en font un module écrit à la main.
	 */
	private function isWrapper(string $source): bool {

		$code = trim(preg_replace('#^//.*$#m', '', $source));
		$option = "(?:[a-z]+: '[a-z]+'|graine)";

		if(preg_match(
			"#^import \{ build as (\w+) \} from '\./([\w.-]+)\.js';\s+".
			"(?:export \{ GRAINES \} from '\./\\2\.js';\s+)?".
			"export function build\(THREE, helpers, \{ graine = 1 \} = \{\}\) \{\s+".
			"return \\1\(THREE, helpers, \{ ".$option."(?:, ".$option.")* \}\);\s+\}$#D",
			$code,
			$matches
		) !== 1) {
			return FALSE;
		}

		$path = $this->getDirectory().'/model/'.$matches[2].'.js';

		return is_file($path) and str_contains(file_get_contents($path), 'Généré par Blender depuis');

	}

	/**
	 * Un module dit d'où il vient par son en-tête : l'export de Blender, ou le générateur de `3d-batiment`
	 * qui l'engendre depuis sa fiche. Une enveloppe n'en porte pas et se reconnait à sa forme (isWrapper()). Tout autre
	 * module est écrit à la main.
	 */
	public function testEveryModelComesFromBlender(): void {

		$handwritten = [];
		foreach(glob($this->getDirectory().'/model/*.js') as $path) {

			$source = file_get_contents($path);

			if(
				basename($path) !== 'helpers.js' and
				str_contains($source, 'Généré par Blender') === FALSE and
				str_contains($source, 'Engendré par le skill 3d-batiment') === FALSE and
				$this->isWrapper($source) === FALSE
			) {
				$handwritten[] = basename($path, '.js');
			}

		}

		$this->assertTrue(count($handwritten) < count(glob($this->getDirectory().'/model/*.js')), "la sentinelle prend tous les modules pour écrits à la main : elle ne sait plus lire leur en-tête");

		$new = array_values(array_diff($handwritten, self::HANDWRITTEN));
		$stale = array_values(array_diff(self::HANDWRITTEN, $handwritten));

		$this->assertEquals([], $new, "modules écrits à la main alors qu'un modèle 3D se fait dans Blender et s'exporte par l'outil d'export du skill 3d (« L'outil : Blender ») : ".implode(', ', $new));
		$this->assertEquals([], $stale, "modules de HANDWRITTEN qui viennent désormais de Blender ou n'existent plus, à retirer de la liste : ".implode(', ', $stale));

	}

	/**
	 * Le matériau du décor, des personnages et des animaux ne peint que la face avant d'un triangle (`sceneDecor.js`,
	 * `crew.js`), celui des cultures peint les deux (`crop.js`). Les modèles que le catalogue des espèces ne cite pas sont
	 * donc ceux qu'une lame d'une seule épaisseur ou une surface retournée perce : l'herbe se voit au travers, et le trou
	 * tourne avec la caméra. Une scène qui poserait en décor le modèle d'une espèce le percerait sans que cette liste le voie.
	 */
	public function testNoSingleSidedModelIsPierced(): void {

		$cited = [];
		foreach(json_decode(file_get_contents($this->getDirectory().'/model/species.json'), TRUE) as $entry) {
			array_push($cited, $entry['module'] ?? $entry['slug'], $entry['fruitModule'] ?? NULL, $entry['pickedModule'] ?? NULL);
		}

		$slugs = array_values(array_filter(
			array_keys($this->getIndex()['models']),
			fn($slug) => in_array($this->getModule(str_ends_with($slug, '.leger') ? substr($slug, 0, -strlen('.leger')) : $slug), $cited) === FALSE
		));

		$this->assertTrue(count($slugs) > 0, "la sentinelle prend tous les modèles pour des cultures : elle ne sait plus lire species.json");

		$shares = FacingTest::getShares($this, $this->getDirectory().'/static/model', $slugs);

		// Sans mesure, l'échec est déjà compté, et aucune entrée de PIERCED n'est à retirer
		if($shares === []) {
			return;
		}

		$pierced = array_filter($shares, fn($share) => $share > FacingTest::SHARE);

		$new = array_diff_key($pierced, self::PIERCED);
		$stale = array_keys(array_diff_key(self::PIERCED, $pierced));

		$this->assertEquals([], $new, "modèles que la scène peint d'une seule face et qu'elle troue, avec la part vue de dos en pourcentage (dans Blender, retourner la surface qui ne se voit que d'un côté, et fermer ou doubler la lame qui se voit des deux, puis réexporter et recuire) : ".implode(', ', array_map(fn($slug) => $slug.' ('.$new[$slug].')', array_keys($new))));
		$this->assertEquals([], $stale, "modèles de PIERCED que la scène ne troue plus ou qui n'existent plus, à retirer de la liste : ".implode(', ', $stale));

	}

}
