<?php
namespace map;

/**
 * La courge, le melon ou la salade que disent les tags d'une variété (`SceneLib::getKind()`) : une butternut et une spaghetti se plantent
 * sous l'espèce « Courge », un charentais sous l'espèce « Melon », une batavia sous l'espèce « Laitue ». Les tags d'une variété sont ceux que la structure lui a cochés,
 * sinon ceux de sa variété de référence. Au moindre doute, la culture garde le modèle de son espèce : une sorte mal lue montre une plante
 * que la structure ne cultive pas.
 *
 * Une racine, un bulbe, une côte de blette ou une courgette n'a que sa couleur à dire : un oignon rouge est l'oignon repeint. Le radis de
 * tous les mois, lui, change de forme quand il est rond.
 *
 * Que la sorte arrive au plan, à la page publique et au bourg se lit dans `Scene.t.php`, `ScenePublic.t.php` et `PlanSquash.t.php`, le
 * fruit qu'une courge en reçoit dans `SceneGroundFruits.t.php`.
 *
 * Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=SceneKind
 */
class SceneKindTest extends \Test {

	/** Les espèces dont les sortes se plantent sur le même pied, et ne se distinguent que par leurs fruits. */
	const array FRUITED = ['courge', 'melon', 'tomate', 'poivron', 'haricot'];

	/** Les triangles d'un pied et de ses fruits, au plus. */
	const int HEAVIEST = 900;

	/** Une batavia rouge, qui est au catalogue la batavia repeinte par l'alias « Batavia rouge » (`base/scene/model/alias.json`). */
	const string RED = 'laitue-batavia~batavia-rouge';

	public function testTypeOfAVariety(): void {

		foreach([
			['courge', ['butternut'], 'butternut'],
			['courge', ['f1', 'butternut'], 'butternut'],
			['courge', ['potimarron'], 'potimarron'],
			['courge', ['spaghetti'], 'courge-spaghetti'],
			['courge', ['potiron'], NULL],
			['courge', ['citrouille'], NULL],
			['courge', ['musquee'], NULL],
			['courge', ['orange'], NULL],
			['courge', ['f1'], NULL],
			['courge', [], NULL],
			['melon', ['charentais'], 'melon-charentais'],
			['melon', ['f1', 'galia'], 'melon-galia'],
			['melon', ['jaune'], 'melon-jaune'],
			['melon', ['vert'], 'melon-vert'],
			['melon', ['f1'], NULL],
			['melon', [], NULL],
			['laitue', ['batavia'], 'laitue-batavia'],
			['laitue', ['romaine'], 'laitue-romaine'],
			['laitue', ['sucrine'], 'sucrine'],
			['laitue', ['pommee'], 'laitue-pommee'],
			['laitue', ['beurre'], 'laitue-pommee'],
			['laitue', ['pommee', 'beurre'], 'laitue-pommee'],
			['laitue', ['feuille-de-chene'], NULL],
			['laitue', ['rougette'], NULL],
			['laitue', ['verte'], NULL],
			['laitue', ['blonde'], NULL],
			['laitue', [], NULL],
			['radis-botte', ['rond'], 'radis-botte-rond'],
			['radis-botte', ['f1', 'rond', 'rouge'], 'radis-botte-rond'],
			['radis-botte', ['rond', 'rose'], 'radis-botte-rond'],
			['radis-botte', ['demi-long', 'rouge'], NULL],
			['radis-botte', ['long'], NULL],
			['radis-botte', ['rouge'], NULL],
		] as [$fqn, $tags, $expected]) {
			$this->assertEquals($expected, SceneLib::getKind($fqn, [[$tags, []]]), $fqn.', tags de la structure : '.implode(', ', $tags));
			$this->assertEquals($expected, SceneLib::getKind($fqn, [[[], $tags]]), $fqn.', tags du référentiel : '.implode(', ', $tags));
		}

	}

	/** Le type et la couleur se cherchent chacun de son côté : ce que la structure ne dit pas, sa variété de référence le dit. */
	public function testTheStructureSpeaksBeforeTheReference(): void {

		foreach([
			['courge', ['f1'], ['f1', 'butternut'], 'butternut'],
			['courge', ['potimarron'], ['butternut'], 'potimarron'],
			['courge', ['potiron'], ['potimarron'], NULL],
			['courge', ['vert'], ['potimarron', 'orange'], NULL],
			['courge', ['orange'], ['potimarron', 'vert'], 'potimarron'],
			['courge', ['rouge'], ['potimarron', 'vert'], 'potimarron'],
			['courge', ['jaune'], ['potimarron', 'vert'], 'potimarron'],
			['courge', ['rose'], ['potimarron', 'vert'], 'potimarron'],
			['courge', ['f1'], ['potimarron', 'vert'], NULL],
			['courge', ['orange'], ['spaghetti'], 'courge-spaghetti-orange'],
			['courge', ['spaghetti'], ['spaghetti', 'orange'], 'courge-spaghetti-orange'],
			['courge', ['jaune'], ['spaghetti', 'orange'], 'courge-spaghetti'],
			['melon', ['f1'], ['f1', 'charentais'], 'melon-charentais'],
			['melon', ['vert'], ['charentais'], 'melon-vert'],
			['laitue', ['rouge'], ['batavia'], self::RED],
			['laitue', ['batavia'], ['rouge'], self::RED],
			['laitue', ['batavia', 'verte'], ['batavia', 'rouge'], 'laitue-batavia'],
			['laitue', ['rouge'], ['batavia', 'blonde'], self::RED],
			['laitue', ['pommee'], ['batavia', 'rouge'], NULL],
			['laitue', ['pommee'], ['batavia', 'verte'], 'laitue-pommee'],
		] as [$fqn, $tags, $tagsReference, $expected]) {
			$this->assertEquals($expected, SceneLib::getKind($fqn, [[$tags, $tagsReference]]), $fqn.', la structure dit : '.implode(', ', $tags).' ; le référentiel dit : '.implode(', ', $tagsReference));
		}

	}

	/** La batavia est la seule salade que la scène dessine en rouge, la spaghetti la seule courge en deux couleurs, et aucun potimarron n'y est vert. */
	public function testColorOfAVariety(): void {

		foreach([
			['laitue', ['batavia', 'rouge'], self::RED],
			['laitue', ['batavia', 'brune'], self::RED],
			['laitue', ['batavia', 'rougette'], self::RED],
			['laitue', ['batavia', 'brune', 'rouge'], self::RED],
			['laitue', ['batavia', 'verte'], 'laitue-batavia'],
			['laitue', ['batavia', 'blonde'], 'laitue-batavia'],
			['laitue', ['romaine', 'rouge'], NULL],
			['laitue', ['sucrine', 'rouge'], NULL],
			['laitue', ['pommee', 'rouge'], NULL],
			['laitue', ['beurre', 'brune'], NULL],
			['laitue', ['romaine', 'verte'], 'laitue-romaine'],
			['laitue', ['batavia', 'verte', 'rouge'], 'laitue-batavia'],
			['laitue', ['romaine', 'blonde', 'rouge'], 'laitue-romaine'],
			['courge', ['potimarron', 'orange'], 'potimarron'],
			['courge', ['potimarron', 'vert'], NULL],
			['courge', ['potimarron', 'bleu'], NULL],
			['courge', ['potimarron', 'noir'], NULL],
			['courge', ['potimarron', 'orange', 'vert'], NULL],
			['courge', ['butternut', 'vert'], 'butternut'],
			['courge', ['spaghetti', 'jaune'], 'courge-spaghetti'],
			['courge', ['spaghetti', 'orange'], 'courge-spaghetti-orange'],
			['courge', ['f1', 'orange', 'spaghetti'], 'courge-spaghetti-orange'],
			['courge', ['spaghetti', 'vert'], NULL],
			['courge', ['spaghetti', 'rouge'], NULL],
			['courge', ['spaghetti', 'rose'], NULL],
			['courge', ['spaghetti', 'jaune', 'orange'], NULL],
		] as [$fqn, $tags, $expected]) {
			$this->assertEquals($expected, SceneLib::getKind($fqn, [[$tags, []]]), $fqn.', tags : '.implode(', ', $tags));
		}

	}

	public function testVarietyOfTwoTypes(): void {

		foreach([
			['courge', ['butternut', 'potimarron'], NULL],
			['courge', ['butternut', 'potiron'], NULL],
			['courge', ['butternut', 'citrouille'], NULL],
			['courge', ['potimarron', 'musquee'], NULL],
			['laitue', ['batavia', 'pommee'], NULL],
			['laitue', ['batavia', 'feuille-de-chene'], NULL],
			// Une butternut est une courge musquée
			['courge', ['butternut', 'musquee'], 'butternut'],
			['courge', ['butternut', 'musquee', 'potiron'], NULL],
			// Un potimarron se dit aussi potiron
			['courge', ['potimarron', 'potiron'], 'potimarron'],
			['courge', ['butternut', 'potimarron', 'potiron'], NULL],
			['courge', ['spaghetti', 'butternut'], NULL],
			['courge', ['spaghetti', 'potiron', 'orange'], NULL],
			['courge', ['spaghetti', 'musquee'], NULL],
			['melon', ['charentais', 'galia'], NULL],
			['melon', ['charentais', 'vert'], NULL],
			['melon', ['jaune', 'vert'], NULL],
			// Un charentais et un galia jaunissent en mûrissant
			['melon', ['charentais', 'jaune'], 'melon-charentais'],
			['melon', ['galia', 'jaune'], 'melon-galia'],
			['melon', ['charentais', 'galia', 'jaune'], NULL],
		] as [$fqn, $tags, $expected]) {
			$this->assertEquals($expected, SceneLib::getKind($fqn, [[$tags, []]]), $fqn.', tags : '.implode(', ', $tags));
		}

	}

	/** Une culture ne prend une sorte que si toutes ses variétés la disent, couleur comprise. */
	public function testSeveralVarieties(): void {

		foreach([
			['courge', [['butternut'], ['f1', 'butternut']], 'butternut'],
			['courge', [['butternut'], ['potimarron']], NULL],
			['courge', [['butternut'], []], NULL],
			['courge', [['potimarron', 'orange'], ['potimarron', 'vert']], NULL],
			['courge', [['spaghetti'], ['spaghetti', 'orange']], NULL],
			['melon', [['charentais'], ['f1', 'charentais']], 'melon-charentais'],
			['melon', [['charentais'], ['galia']], NULL],
			['melon', [['charentais'], []], NULL],
			['laitue', [['batavia', 'rouge'], ['batavia', 'brune']], self::RED],
			['laitue', [['batavia', 'rouge'], ['batavia', 'verte']], NULL],
			['laitue', [['batavia', 'rouge'], ['batavia']], NULL],
			['laitue', [['batavia', 'verte'], ['batavia']], 'laitue-batavia'],
			['laitue', [['sucrine', 'verte'], ['sucrine', 'rouge']], NULL],
			['laitue', [['batavia'], ['romaine']], NULL],
			['laitue', [], NULL],
		] as [$fqn, $varieties, $expected]) {
			$this->assertEquals($expected, SceneLib::getKind($fqn, array_map(fn(array $tags) => [$tags, []], $varieties)), $fqn.', tags de la structure par variété : '.json_encode($varieties));
			$this->assertEquals($expected, SceneLib::getKind($fqn, array_map(fn(array $tags) => [[], $tags], $varieties)), $fqn.', tags du référentiel par variété : '.json_encode($varieties));
		}

	}

	/**
	 * Une couleur suffit à une racine, un bulbe, une côte ou une courgette. Celle que le modèle montre déjà, une couleur sans dessin et deux
	 * couleurs qui se contredisent laissent l'espèce comme elle est.
	 */
	public function testColorAlone(): void {

		foreach([
			['oignon', ['rouge'], 'oignon~oignon-rouge'],
			['oignon', ['f1', 'rose'], 'oignon~oignon-rouge'],
			['oignon', ['blanc'], 'oignon~oignon-blanc'],
			['oignon', ['blanc', 'botte'], 'oignon~oignon-blanc'],
			['oignon', ['jaune'], NULL],
			['oignon', ['conservation'], NULL],
			['oignon', [], NULL],
			['oignon', ['rouge', 'blanc'], NULL],
			['oignon', ['rouge', 'jaune'], NULL],
			['navet', ['jaune', 'rond'], 'navet~navet-jaune'],
			['navet', ['blanc'], 'navet~navet-blanc'],
			['navet', ['violet'], NULL],
			['navet', ['plat', 'rose'], NULL],
			['navet', ['violet', 'blanc'], NULL],
			['blette', ['blanche'], 'blette~blette-blanche'],
			['blette', ['blanche', 'a-couper'], 'blette~blette-blanche'],
			['blette', ['multicolore'], NULL],
			['blette', ['jaune'], NULL],
			['blette', ['blanche', 'verte'], NULL],
			['blette', ['blanche', 'jaune'], NULL],
			['radis-rave', ['blanc'], 'radis-rave~radis-rave-blanc'],
			['radis-rave', ['violet'], 'radis-rave~radis-rave-violet'],
			['radis-rave', ['rose'], 'radis-rave~radis-rave-rose'],
			['radis-rave', ['rouge'], 'radis-rave~radis-rave-rose'],
			['radis-rave', ['noir', 'rond'], NULL],
			['radis-rave', ['noir', 'violet'], NULL],
			['chou-rave', ['violet'], 'chou-rave~chou-rave-violet'],
			['chou-rave', ['blanc'], NULL],
			['chou-rave', ['blanc', 'violet'], NULL],
			['carotte', ['violette'], 'carotte~carotte-violette'],
			['carotte', ['jaune', 'longue'], 'carotte~carotte-jaune'],
			['carotte', ['orange'], NULL],
			['carotte', ['rouge'], NULL],
			['carotte', ['jaune', 'violette'], NULL],
			['betterave', ['jaune'], 'betterave~betterave-jaune'],
			['betterave', ['rouge'], NULL],
			['betterave', ['blanche'], NULL],
			['betterave', ['jaune', 'blanche'], NULL],
			['courgette', ['jaune', 'longue'], 'courgette~courgette-jaune'],
			['courgette', ['verte'], NULL],
			['courgette', ['blanche'], NULL],
			['courgette', ['jaune', 'verte'], NULL],
			['radis-botte', ['rond', 'violet'], NULL],
			['radis-botte', ['rond', 'blanc'], NULL],
			['radis-botte', ['rond', 'demi-long'], NULL],
		] as [$fqn, $tags, $expected]) {
			$this->assertEquals($expected, SceneLib::getKind($fqn, [[$tags, []]]), $fqn.', tags de la structure : '.implode(', ', $tags));
			$this->assertEquals($expected, SceneLib::getKind($fqn, [[[], $tags]]), $fqn.', tags du référentiel : '.implode(', ', $tags));
		}

		$this->assertEquals('oignon~oignon-rouge', SceneLib::getKind('oignon', [[['f1'], ['rouge', 'f1']]]), 'la structure n\'a coché que F1, la référence dit rouge');
		$this->assertEquals(NULL, SceneLib::getKind('oignon', [[['jaune'], ['rouge']]]), 'la structure dit jaune, la référence rouge');

		foreach([
			['oignon', [['rouge'], ['rose']], 'oignon~oignon-rouge'],
			['oignon', [['rouge'], ['blanc']], NULL],
			['oignon', [['rouge'], ['jaune']], NULL],
			['oignon', [['rouge'], []], NULL],
			['radis-botte', [['rond'], ['demi-long']], NULL],
			['radis-botte', [['rond'], ['rond', 'rouge']], 'radis-botte-rond'],
		] as [$fqn, $varieties, $expected]) {
			$this->assertEquals($expected, SceneLib::getKind($fqn, array_map(fn(array $tags) => [$tags, []], $varieties)), $fqn.', tags par variété : '.json_encode($varieties));
		}

	}

	/**
	 * Chaque autre couleur que l'espèce accepte contredit celle d'une sorte : une couleur que la règle ne connait pas se tait, et une blette
	 * blanche et rouge se dessinerait blanche.
	 */
	public function testEveryOtherColorContradicts(): void {

		foreach([
			['oignon', ['rouge'], ['blanc', 'jaune']],
			['oignon', ['rose'], ['blanc', 'jaune']],
			['oignon', ['blanc'], ['rouge', 'rose', 'jaune']],
			['navet', ['jaune'], ['violet', 'rose', 'blanc']],
			['navet', ['blanc'], ['violet', 'rose', 'jaune']],
			['blette', ['blanche'], ['jaune', 'multicolore', 'rouge', 'verte']],
			['radis-rave', ['blanc'], ['noir', 'violet', 'rose', 'rouge']],
			['radis-rave', ['violet'], ['noir', 'blanc', 'rose', 'rouge']],
			['radis-rave', ['rose'], ['noir', 'blanc', 'violet']],
			['chou-rave', ['violet'], ['blanc', 'vert']],
			['carotte', ['violette'], ['orange', 'jaune', 'blanche', 'rouge']],
			['carotte', ['jaune'], ['orange', 'violette', 'blanche', 'rouge']],
			['betterave', ['jaune'], ['rouge', 'blanche']],
			['courgette', ['jaune'], ['verte', 'blanche']],
			['tomate', ['jaune'], ['rouge', 'rose', 'noire', 'orange', 'verte', 'blanche']],
			['tomate', ['noire'], ['rouge', 'rose', 'jaune', 'orange', 'verte', 'blanche']],
			['tomate', ['cerise'], ['allongee', 'coeur-de-boeuf']],
			['tomate', ['coeur-de-boeuf'], ['allongee', 'cocktail']],
			['poivron', ['rouge'], ['jaune', 'orange', 'chocolat', 'vert', 'violet', 'blanc']],
			['poivron', ['jaune'], ['rouge', 'orange', 'chocolat', 'vert', 'violet', 'blanc']],
			['poivron', ['orange'], ['rouge', 'jaune', 'chocolat', 'vert', 'violet', 'blanc']],
			['poivron', ['chocolat'], ['rouge', 'jaune', 'orange', 'vert', 'violet', 'blanc']],
			['haricot', ['beurre'], ['vert', 'violet']],
			['haricot', ['violet'], ['vert', 'beurre']],
			['radis-botte', ['rond', 'rouge'], ['blanc', 'violet']],
			['radis-botte', ['rond', 'rose'], ['blanc', 'violet']],
		] as [$fqn, $tags, $others]) {

			$this->assertDiffer(NULL, SceneLib::getKind($fqn, [[$tags, []]]), $fqn.' a une sorte pour : '.implode(', ', $tags));

			foreach($others as $other) {
				$this->assertEquals(NULL, SceneLib::getKind($fqn, [[[...$tags, $other], []]]), $fqn.', mots qui se contredisent : '.implode(', ', [...$tags, $other]));
			}

		}

	}

	/** Une tomate ou un poivron dit sa forme, sa couleur ou les deux, un haricot sa couleur : la forme se garde quand sa couleur n'a pas de dessin. */
	public function testFormAndColorOfAFruit(): void {

		foreach([
			['tomate', ['cerise'], 'tomate-cerise'],
			['tomate', ['cocktail', 'f1'], 'tomate-cerise'],
			['tomate', ['cerise', 'ronde', 'rouge'], 'tomate-cerise'],
			['tomate', ['cerise', 'jaune'], 'tomate-cerise-jaune'],
			['tomate', ['cerise', 'noire'], 'tomate-cerise-noire'],
			['tomate', ['cerise', 'rouge', 'jaune'], NULL],
			['tomate', ['cerise', 'orange'], 'tomate-cerise'],
			['tomate', ['cerise', 'verte'], 'tomate-cerise'],
			['tomate', ['coeur-de-boeuf'], 'tomate-coeur'],
			['tomate', ['coeur-de-boeuf', 'rouge'], 'tomate-coeur'],
			['tomate', ['coeur-de-boeuf', 'rose'], 'tomate-coeur'],
			['tomate', ['coeur-de-boeuf', 'noire'], 'tomate-coeur'],
			['tomate', ['coeur-de-boeuf', 'jaune'], 'tomate-coeur'],
			['tomate', ['allongee'], 'tomate-allongee'],
			['tomate', ['allongee', 'noire'], 'tomate-allongee-noire'],
			['tomate', ['allongee', 'jaune'], 'tomate-allongee'],
			['tomate', ['allongee', 'cerise'], NULL],
			['tomate', ['noire', 'ancienne'], 'tomate-noire'],
			['tomate', ['jaune'], 'tomate-jaune'],
			['tomate', ['jaune', 'noire'], NULL],
			['tomate', ['rouge'], NULL],
			['tomate', ['ronde', 'grappe'], NULL],
			['tomate', ['orange'], NULL],
			['tomate', ['f1'], NULL],
			['tomate', [], NULL],
			['poivron', ['rouge', 'carre'], 'poivron-rouge'],
			['poivron', ['jaune'], 'poivron-jaune'],
			['poivron', ['orange'], 'poivron-orange'],
			['poivron', ['chocolat'], 'poivron-chocolat'],
			['poivron', ['cornu'], 'poivron-cornu'],
			['poivron', ['cornu', 'long', 'rouge'], 'poivron-cornu'],
			['poivron', ['cornu', 'long', 'jaune'], 'poivron-cornu-jaune'],
			['poivron', ['cornu', 'orange'], 'poivron-cornu'],
			['poivron', ['rouge', 'jaune'], NULL],
			['poivron', ['violet'], NULL],
			['poivron', ['long'], NULL],
			['haricot', ['beurre', 'nain'], 'haricot-beurre'],
			['haricot', ['violet', 'a-rames'], 'haricot-violet'],
			['haricot', ['vert'], NULL],
			['haricot', ['beurre', 'violet'], NULL],
			['haricot', ['beurre', 'vert'], NULL],
		] as [$fqn, $tags, $expected]) {
			$this->assertEquals($expected, SceneLib::getKind($fqn, [[$tags, []]]), $fqn.', tags de la structure : '.implode(', ', $tags));
			$this->assertEquals($expected, SceneLib::getKind($fqn, [[[], $tags]]), $fqn.', tags du référentiel : '.implode(', ', $tags));
		}

		$this->assertEquals('tomate-cerise-jaune', SceneLib::getKind('tomate', [[['jaune'], ['cerise', 'rouge']]]), 'la structure dit jaune, la référence cerise et rouge');

		foreach([
			['tomate', [['cerise'], ['cerise', 'rouge']], 'tomate-cerise'],
			['tomate', [['cerise'], ['cerise', 'jaune']], NULL],
			['tomate', [['cerise'], ['coeur-de-boeuf']], NULL],
			['tomate', [['cerise'], []], NULL],
			['poivron', [['rouge'], ['jaune']], NULL],
			['haricot', [['vert'], ['beurre']], NULL],
		] as [$fqn, $varieties, $expected]) {
			$this->assertEquals($expected, SceneLib::getKind($fqn, array_map(fn(array $tags) => [$tags, []], $varieties)), $fqn.', tags par variété : '.json_encode($varieties));
		}

	}

	/**
	 * Les pièces qu'une sorte montre d'une autre couleur que son espèce, au modèle plein et à la variante légère, une courgette avec ses fruits,
	 * et la couleur qu'elles y prennent. Tout le reste du pied garde la sienne : un oignon rouge a des feuilles d'oignon.
	 */
	public function testColorPaintsTheVegetableAndNothingElse(): void {

		$expected = [
			'oignon~oignon-rouge' => ['oignon', ['e39a2c', 'b8651f'], 'red'],
			'oignon~oignon-blanc' => ['oignon', ['e39a2c', 'b8651f'], 'white'],
			'navet~navet-jaune' => ['navet', ['f4f0e8', '8e3f86'], 'yellow'],
			'navet~navet-blanc' => ['navet', ['8e3f86'], 'white'],
			'blette~blette-blanche' => ['blette', ['f2c230', 'd4283f'], 'white'],
			'radis-rave~radis-rave-blanc' => ['radis-rave', ['2a2724', '4b463f'], 'white'],
			'radis-rave~radis-rave-violet' => ['radis-rave', ['2a2724', '4b463f'], 'purple'],
			'radis-rave~radis-rave-rose' => ['radis-rave', ['2a2724', '4b463f'], 'red'],
			'radis-botte-rond' => ['radis-rave', ['2a2724', '4b463f'], 'red'],
			'chou-rave~chou-rave-violet' => ['chou-rave', ['c9dc94', 'a9c977'], 'purple'],
			'carotte~carotte-violette' => ['carotte', ['f27a12'], 'purple'],
			'carotte~carotte-jaune' => ['carotte', ['f27a12'], 'yellow'],
			'betterave~betterave-jaune' => ['betterave', ['b81f47', '8e1f3f', '8a1238'], 'yellow'],
			'courgette~courgette-jaune' => ['courgette', ['1f4f1c'], 'yellow'],
		];

		$kinds = [];
		foreach(SceneLib::KINDS_BY_TAG as $fqn => $family) {
			if(in_array($fqn, ['laitue', ...self::FRUITED]) === FALSE) {
				array_push($kinds, ...$this->getFruitKinds($fqn));
			}
		}

		sort($kinds);
		$sorted = array_keys($expected);
		sort($sorted);

		$this->assertEquals($sorted, $kinds, 'chaque sorte qu\'une couleur distingue est à éprouver ici');

		$painted = $this->evalNode('
			require("node:module").register("file://" + '.json_encode(LIME_DIRECTORY.'/base/scene/bake/resolve.mjs').');

			(async () => {

				const { readFileSync } = await import("node:fs");
				const directory = '.json_encode(LIME_DIRECTORY.'/base/scene/').';
				const load = name => import("file://" + directory + "static/" + name + ".js");
				const read = name => JSON.parse(readFileSync(directory + name + ".json", "utf8"));

				const THREE = await load("lib/three-0.170.0.module.min"), addons = await load("lib/three-0.170.0.BufferGeometryUtils");
				const { sceneCreateGeometry } = await load("js/geometry");
				const { sceneBuildModel } = await load("js/model");
				const { sceneCreateSpecies } = await load("js/species");
				const { sceneCreateCrop } = await load("js/crop");

				const catalog = sceneCreateSpecies({ species: read("model/species"), alias: read("model/alias") });
				const crop = sceneCreateCrop(THREE, addons, sceneCreateGeometry(THREE, addons), sceneBuildModel, catalog.woody);
				const bin = readFileSync(directory + "static/model/models.bin");
				const baked = { index: read("static/model/models"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.length) };

				// Les couleurs d\'un pied, triangle par triangle : la fusion garde leur ordre
				const colors = ({ geometry: { index, attributes: { color } } }) => Array.from({ length: index.count / 3 }, (_, face) => new THREE.Color().fromBufferAttribute(color, index.getX(face * 3)).getHexString());

				const out = {};

				for(const [slug, [module]] of Object.entries('.json_encode($expected).')) {
					out[slug] = [false, true].map(light => {

						const entry = catalog.get(slug, "");

						if(entry?.slug !== slug) {
							return null;
						}

						const plain = { ...catalog.get(module, ""), slug: "plain", module };
						const models = crop.models(baked, [plain, entry], { light });
						const [before, after] = ["plain", slug].map(key => colors(models.get(key).dressed ?? models.get(key)));

						return (before.length === after.length) ? Object.fromEntries(before.map((color, face) => [color, after[face]]).filter(([from, to]) => from !== to)) : null;

					});
				}

				process.stdout.write(JSON.stringify(out));

			})();
		');

		if($painted === NULL) {
			return;
		}

		foreach($expected as $slug => [$module, $colors, $family]) {

			sort($colors);

			foreach(['plein', 'léger'] as $position => $weight) {

				$repainted = $painted[$slug][$position] ?? [];
				$changed = array_keys($repainted);
				sort($changed);

				$this->assertEquals($colors, $changed, 'la sorte « '.$slug.' », pied '.$weight.', change ces couleurs de « '.$module.' » et elles seules');
				$this->assertEquals([], array_filter($repainted, fn(string $color) => $this->getColorFamily($color) !== $family), 'la sorte « '.$slug.' », pied '.$weight.' : teintes hors de la famille « '.$family.' »');

			}

		}

	}

	/**
	 * Une sorte se plante et se récolte comme son espèce : le radis rond emprunte la boule du radis rave et garde les rangs du radis botte,
	 * une blette blanche se cueille en feuilles vertes.
	 */
	public function testKindKeepsTheHabitOfItsSpecies(): void {

		$species = array_column(json_decode(file_get_contents(LIME_DIRECTORY.'/base/scene/model/species.json'), TRUE), NULL, 'slug');
		$alias = json_decode(file_get_contents(LIME_DIRECTORY.'/base/scene/model/alias.json'), TRUE);
		$habit = array_flip(['family', 'leaf', 'sink', 'rows', 'pitch', 'size']);

		$this->assertEquals(array_intersect_key($species['radis-botte'], $habit), array_intersect_key($species['radis-botte-rond'], $habit), 'le radis rond se plante comme le radis botte (base/scene/model/species.json)');
		$this->assertEquals('#72a352', ($alias['blette blanche'][2] + $species['blette'])['color'], 'le tas d\'une blette blanche a la couleur de ses feuilles (colorOf(), production/map/static/js/scene.js)');

		foreach(['tomate', 'poivron', 'haricot'] as $fqn) {
			foreach($this->getFruitKinds($fqn) as $slug) {
				$this->assertEquals(array_intersect_key($species[$fqn], $habit), array_intersect_key($species[$slug] ?? [], $habit), '« '.$slug.' » se plante comme son espèce (base/scene/model/species.json)');
			}
		}

	}

	/** Une espèce ne lit que ses tags : une « Sucrine » de courge est celle du Berry. */
	public function testOtherSpecies(): void {

		foreach([
			['mais', ['butternut']],
			['chicoree-frisee', ['batavia']],
			[NULL, ['butternut']],
			[NULL, ['batavia']],
			['courge', ['sucrine']],
			['laitue', ['butternut']],
			['melon', ['spaghetti']],
			['courge', ['charentais']],
			['piment', ['cornu', 'rouge']],
			['aubergine', ['ronde']],
			['pois', ['violet']],
			['pasteque', ['jaune']],
			['panais', ['jaune']],
			['oignon', ['rond']],
			['betterave', ['violette']],
		] as [$fqn, $tags]) {
			$this->assertEquals(NULL, SceneLib::getKind($fqn, [[$tags, $tags]]), 'espèce '.($fqn ?? 'de la structure').', tags : '.implode(', ', $tags));
		}

	}

	/** Une espèce créée par la structure n'a pas de tags : c'est son nom, au catalogue, qui lui donne un modèle. */
	public function testSpeciesOfTheStructureKeepsAModel(): void {

		$expected = [
			'Butternut' => 'butternut',
			'Courge butternut' => 'butternut',
			'Courge Butternut' => 'butternut',
			'Potimarron' => 'potimarron',
			'Courge potimarron' => 'potimarron',
			'Potimaron' => 'potimarron',
			'Potimarion' => 'potimarron',
			'Courge potimaron' => 'potimarron',
			'Potimarrons' => 'potimarron',
			'Potiron' => 'courge',
			'Courges' => 'courge',
			'Courge spaghetti' => 'courge-spaghetti',
			'Courge spaguetti' => 'courge-spaghetti',
			'Courge spaghetti orange' => 'courge-spaghetti-orange',
			'MELON CHARENTAIS' => 'melon-charentais',
			'Melon galia' => 'melon-galia',
			'Melon jaune' => 'melon-jaune',
			'Melon vert' => 'melon-vert',
			'Melon' => 'melon',
			'Salade' => 'laitue',
			'Salades' => 'laitue',
			'Laitue 2ème succession' => 'laitue',
			'Laitues 3ème série' => 'laitue',
			'Sucrine' => 'sucrine',
			'Batavia' => 'laitue-batavia',
			'batavia PC' => 'laitue-batavia',
			'Batavia blonde Amaroza' => 'laitue-batavia',
			'Batavia blonde ferega' => 'laitue-batavia',
			'BATAVIA REINE DES GLACES' => 'laitue-batavia',
			'Salade | Batavia' => 'laitue-batavia',
			'Batavia V' => 'laitue-batavia',
			'Laitue bata' => 'laitue-batavia',
			'Laitue romaine' => 'laitue-romaine',
			'Iceberg' => 'laitue-pommee',
			'Oignon rouge' => 'oignon~oignon-rouge',
			'OIGNON BLANC' => 'oignon~oignon-blanc',
			'Oignon' => 'oignon',
			'Carotte violette' => 'carotte~carotte-violette',
			'Radis rond' => 'radis-botte-rond',
			'Radis botte' => 'radis-botte',
			'Tomate cerise' => 'tomate-cerise',
			'TOMATE COEUR DE BOEUF' => 'tomate-coeur',
			'Tomate ancienne' => 'tomate',
			'Tomate' => 'tomate',
			'Haricot beurre' => 'haricot-beurre',
			'Poivron' => 'poivron',
			'Agapanthe' => 'allium~agapanthe',
			'Agératum' => 'ageratum',
			'Carthamus' => 'carthame',
			'Chasmanthium' => 'briza',
			'Eryngium' => 'eryngium',
			'Godetia' => 'clarkia',
			'Hesperis' => 'julienne-des-dames',
			'Lunaria bisannuelle' => 'monnaie-du-pape',
			'Malope' => 'lavatere~malope',
			'Pennisetum' => 'lagurus',
			'Polypogon' => 'lagurus',
			'Tabac d\'ornement' => 'tabac',
			'Tanacetum' => 'tanaisie',
		];

		$drawn = $this->getDrawn(array_map(fn(string $name) => [NULL, $name], [...array_keys($expected), 'SALADE CARMEN']));

		if($drawn === NULL) {
			return;
		}

		foreach($expected as $name => $slug) {
			$this->assertEquals($slug, $drawn[$name][0] ?? NULL, 'espèce « '.$name.' » créée par la structure (base/scene/model/alias.json)');
		}

		$this->assertEquals('laitue-batavia', $drawn['SALADE CARMEN'][1] ?? NULL, 'la « Salade Carmen » est une batavia repeinte');
		$this->assertTrue($this->isRed($drawn['SALADE CARMEN'][2] ?? '#000000'), 'en rouge');

	}

	public function testEveryFruitKindIsDrawnOnThePlantOfItsSpecies(): void {

		$modules = array_column(json_decode(file_get_contents(LIME_DIRECTORY.'/base/scene/model/species.json'), TRUE), 'module', 'slug');

		foreach(self::FRUITED as $fqn) {

			$kinds = array_flip($this->getFruitKinds($fqn));

			$this->assertTrue(count($kinds) > 0, 'des variétés de « '.$fqn.' » ont leur sorte');
			$this->assertEquals([], array_diff_key($kinds, $modules), 'chaque sorte de « '.$fqn.' » a son espèce au catalogue (base/scene/model/species.json)');
			$this->assertEquals([$fqn], array_values(array_unique(array_intersect_key($modules, $kinds))), 'sur le pied de « '.$fqn.' »');

		}

	}

	/** Le pied est le même d'une sorte à l'autre : sans un fruit à elle au socle, une sorte se dessinerait sans fruit, ou comme sa voisine. */
	public function testEveryFruitKindHasItsOwnFruit(): void {

		$slugs = array_merge(...array_map(fn(string $fqn) => [$fqn, ...$this->getFruitKinds($fqn)], self::FRUITED));

		$fruits = $this->evalNode('
			require("node:module").register("file://" + '.json_encode(LIME_DIRECTORY.'/base/scene/bake/resolve.mjs').');

			(async () => {

				const load = name => import("file://" + '.json_encode(LIME_DIRECTORY.'/base/scene/static/').' + name + ".js");
				const THREE = await load("lib/three-0.170.0.module.min"), addons = await load("lib/three-0.170.0.BufferGeometryUtils");
				const { sceneCreateGeometry } = await load("js/geometry");
				const { sceneCreateFruit } = await load("js/fruit");
				const { registry } = sceneCreateFruit(THREE, sceneCreateGeometry(THREE, addons), () => false);

				process.stdout.write(JSON.stringify(Object.fromEntries('.json_encode($slugs).'.map(slug => {
					// Le premier fruit de plusieurs pieds : un poivron ordinaire mêle deux couleurs, et une tomate allongée est une tomate étirée
					const fruits = [0, .4, .8].map(draw => registry[slug]?.(() => draw)[0]).filter(fruit => fruit !== undefined);
					return [slug, (fruits.length === 0) ? null : [fruits[0].shape, fruits[0].color, ...fruits.map(fruit => fruit.color + (fruit.size[1] / fruit.size[0]).toFixed(1))].join(" ")];
				}))));

			})();
		');

		if($fruits === NULL) {
			return;
		}

		$this->assertEquals([], array_keys(array_filter($fruits, fn(?string $fruit) => $fruit === NULL)), 'sortes sans fruit au registre (FRUITS, base/scene/static/js/fruit.js)');
		$this->assertEquals([], array_values(array_diff_key($fruits, array_unique($fruits))), 'sortes dont le fruit a la forme et la couleur d\'une autre');

		// Un fruit blanc au registre est peint dans sa forme : le charentais sur celle du melon brodé n'aurait plus ni sa couleur ni ses sillons
		$shapes = array_map(fn(string $fruit) => explode(' ', $fruit), array_filter($fruits));
		$count = array_count_values(array_column($shapes, 0));

		$this->assertEquals([], array_keys(array_filter($shapes, fn(array $shape) => $shape[1] === '#ffffff' and $count[$shape[0]] > 1)), 'sortes sans couleur à elles, sur la forme d\'une autre');

		$expected = [
			'tomate-noire' => ['boule', 'brown'],
			'tomate-jaune' => ['boule', 'yellow'],
			'tomate-cerise' => ['gousse', 'red'],
			'tomate-cerise-noire' => ['gousse', 'brown'],
			'tomate-cerise-jaune' => ['gousse', 'yellow'],
			'tomate-allongee' => ['boule', 'red'],
			'tomate-allongee-noire' => ['boule', 'brown'],
			'tomate-coeur' => ['coeur', 'red'],
			'poivron-rouge' => ['cloche', 'red'],
			'poivron-jaune' => ['cloche', 'yellow'],
			'poivron-orange' => ['cloche', 'orange'],
			'poivron-chocolat' => ['cloche', 'brown'],
			'poivron-cornu' => ['cone', 'red'],
			'poivron-cornu-jaune' => ['cone', 'yellow'],
			'haricot-beurre' => ['cosse', 'yellow'],
			'haricot-violet' => ['cosse', 'purple'],
		];

		$kinds = array_merge(...array_map(fn(string $fqn) => $this->getFruitKinds($fqn), ['tomate', 'poivron', 'haricot']));

		$this->assertEquals([], [...array_diff($kinds, array_keys($expected)), ...array_diff(array_keys($expected), $kinds)], 'chaque sorte de tomate, de poivron et de haricot a ici le fruit attendu');

		foreach($expected as $slug => $fruit) {
			$this->assertEquals($fruit, [$shapes[$slug][0] ?? NULL, $this->getColorFamily(substr($shapes[$slug][1] ?? '#000000', 1))], 'forme et couleur du fruit de « '.$slug.' »');
		}

	}

	/** Le tour d'une forme à côtes a un sommet par crête et un par creux : sans son quart de tour, il les pose tous à mi-pente et la côte disparait. */
	public function testTheBeefsteakTomatoHasItsRibs(): void {

		$ribs = $this->evalNode('
			require("node:module").register("file://" + '.json_encode(LIME_DIRECTORY.'/base/scene/bake/resolve.mjs').');

			(async () => {

				const load = name => import("file://" + '.json_encode(LIME_DIRECTORY.'/base/scene/static/').' + name + ".js");
				const THREE = await load("lib/three-0.170.0.module.min"), addons = await load("lib/three-0.170.0.BufferGeometryUtils");
				const { sceneCreateGeometry } = await load("js/geometry");
				const { sceneCreateFruit } = await load("js/fruit");
				const { position, color } = sceneCreateFruit(THREE, sceneCreateGeometry(THREE, addons), () => false).shapes().get("coeur").attributes;

				// Les sommets de l\'épaule, un par direction : leur distance à l\'axe et leur clarté
				const around = new Map();
				for(let i = 0; i < position.count; i++) {
					if(Math.abs(position.getY(i) - .24) < .001) {
						const turn = (Math.round(Math.atan2(position.getZ(i), position.getX(i)) * 180 / Math.PI) + 360) % 360;
						around.set(turn, [Math.hypot(position.getX(i), position.getZ(i)), color.getY(i)]);
					}
				}

				process.stdout.write(JSON.stringify([...around].sort(([a], [b]) => a - b).map(([, vertex]) => vertex)));

			})();
		');

		if($ribs === NULL) {
			return;
		}

		$this->assertEquals(10, count($ribs), 'l\'épaule de la coeur-de-boeuf a dix sommets, une crête et un creux par côte');

		$crests = array_filter($ribs, fn(array $vertex, int $position) => $vertex[0] > 1.15 * $ribs[($position + 1) % count($ribs)][0] and $vertex[0] > 1.15 * $ribs[($position + count($ribs) - 1) % count($ribs)][0], ARRAY_FILTER_USE_BOTH);

		$this->assertEquals(5, count($crests), 'cinq crêtes, plus loin de l\'axe que les creux qui les bordent (coeur, SHAPES, base/scene/static/js/fruit.js)');

		$this->assertTrue($crests !== [] and min(array_column($crests, 1)) > max([0, ...array_column(array_diff_key($ribs, $crests), 1)]), 'chaque creux est plus sombre que chaque crête');

	}

	/** Tous les fruits d'un pied ont la couleur et la taille de sa sorte : une grappe de cerises a plus de fruits, plus petits, qu'une grappe de rondes. */
	public function testEveryFruitOfAPlantIsOfItsKind(): void {

		$slugs = array_merge(...array_map(fn(string $fqn) => [$fqn, ...$this->getFruitKinds($fqn)], ['tomate', 'poivron', 'haricot']));

		$plants = $this->evalNode('
			require("node:module").register("file://" + '.json_encode(LIME_DIRECTORY.'/base/scene/bake/resolve.mjs').');

			(async () => {

				const load = name => import("file://" + '.json_encode(LIME_DIRECTORY.'/base/scene/static/').' + name + ".js");
				const THREE = await load("lib/three-0.170.0.module.min"), addons = await load("lib/three-0.170.0.BufferGeometryUtils");
				const { sceneCreateGeometry } = await load("js/geometry");
				const { sceneCreateFruit } = await load("js/fruit");
				const { registry } = sceneCreateFruit(THREE, sceneCreateGeometry(THREE, addons), () => false);

				// Quatre pieds, sans le calice ni le pédoncule d\'un poivron
				process.stdout.write(JSON.stringify(Object.fromEntries('.json_encode($slugs).'.map(slug => {
					const plants = [.1, .4, .6, .9].map(draw => registry[slug](() => draw).filter(({ shape }) => shape !== "cylindre")), fruits = plants.flat();
					return [slug, {
						colors: [...new Set(fruits.map(({ color }) => color))],
						count: Math.min(...plants.map(plant => plant.length)),
						width: Math.max(...fruits.map(({ size }) => size[0])),
						length: Math.min(...fruits.map(({ size }) => size[1]))
					}];
				}))));

			})();
		');

		if($plants === NULL) {
			return;
		}

		$catalog = array_column(json_decode(file_get_contents(LIME_DIRECTORY.'/base/scene/model/species.json'), TRUE), 'color', 'slug');

		$this->assertEquals(2, count($plants['poivron']['colors']), 'le poivron ordinaire mêle deux couleurs');

		foreach(array_diff($slugs, ['tomate', 'poivron', 'haricot']) as $slug) {
			$this->assertEquals([$this->getColorFamily(substr($catalog[$slug], 1))], array_map(fn(string $color) => $this->getColorFamily(substr($color, 1)), $plants[$slug]['colors']), 'tous les fruits de « '.$slug.' » ont une seule couleur, celle de son entrée au catalogue (base/scene/model/species.json)');
		}

		$round = $plants['tomate'];

		foreach(['tomate-cerise', 'tomate-cerise-noire', 'tomate-cerise-jaune'] as $slug) {
			$this->assertTrue($plants[$slug]['count'] >= 3 * $round['count'] and $plants[$slug]['width'] < .6 * $round['width'], '« '.$slug.' » porte bien plus de fruits qu\'une ronde, et bien plus petits : '.json_encode([$plants[$slug], $round]));
		}

		$this->assertTrue($plants['tomate-coeur']['width'] > 1.3 * $round['width'], 'la coeur-de-boeuf est bien plus grosse que la ronde');

		foreach(['tomate-allongee', 'tomate-allongee-noire', 'poivron-cornu', 'poivron-cornu-jaune'] as $slug) {
			$this->assertTrue($plants[$slug]['length'] > 2 * $plants[$slug]['width'], '« '.$slug.' » est plus de deux fois plus haut que large');
		}

	}

	/** Une tomate cerise porte quatre fois plus de fruits qu'une ronde : un pied chargé tient quand même dans son poids, au plus lourd de ses tirages. */
	public function testALoadedPlantStaysLight(): void {

		$slugs = array_merge(...array_map(fn(string $fqn) => [$fqn, ...$this->getFruitKinds($fqn)], self::FRUITED));

		$weights = $this->evalNode('
			require("node:module").register("file://" + '.json_encode(LIME_DIRECTORY.'/base/scene/bake/resolve.mjs').');

			(async () => {

				const { readFileSync } = await import("node:fs");
				const directory = '.json_encode(LIME_DIRECTORY.'/base/scene/').';
				const load = name => import("file://" + directory + "static/" + name + ".js");
				const read = name => JSON.parse(readFileSync(directory + name + ".json", "utf8"));

				const THREE = await load("lib/three-0.170.0.module.min"), addons = await load("lib/three-0.170.0.BufferGeometryUtils");
				const { sceneCreateGeometry } = await load("js/geometry");
				const { sceneCreateFruit } = await load("js/fruit");

				const geometry = sceneCreateGeometry(THREE, addons), { registry, shapes } = sceneCreateFruit(THREE, geometry, () => false);
				const forms = shapes(), { models } = read("static/model/models");
				const modules = new Map(read("model/species").map(({ slug, module }) => [slug, module ?? slug]));

				// Un tirage entier, le même sur tous les postes
				let seed = 7;
				const draw = () => (seed = seed * 48271 % 2147483647) % 1000 / 1000;

				process.stdout.write(JSON.stringify(Object.fromEntries('.json_encode($slugs).'.map(slug => {
					const foot = models[modules.get(slug)].parts.reduce((sum, { count }) => sum + count / 3, 0);
					const fruits = Array.from({ length: 200 }, () => registry[slug](draw).reduce((sum, { shape }) => sum + geometry.triangles(forms.get(shape)), 0));
					return [slug, foot + Math.max(...fruits)];
				}))));

			})();
		');

		if($weights === NULL) {
			return;
		}

		$this->assertEquals($slugs, array_keys($weights), 'chaque sorte est pesée');
		$this->assertEquals([], array_filter($weights, fn(int $weight) => $weight > self::HEAVIEST or $weight < 100), 'pieds chargés de plus de '.self::HEAVIEST.' triangles (FRUITS, base/scene/static/js/fruit.js)');

	}

	/** Les sortes de l'espèce `$fqn` au catalogue, couleurs comprises. */
	private function getFruitKinds(string $fqn): array {

		['types' => $types, 'tints' => $tints] = SceneLib::KINDS_BY_TAG[$fqn];

		return array_values(array_unique(array_filter(array_merge(array_values($types), ...array_map(array_values(...), array_values($tints))))));

	}

	/** La sorte que le serveur donne est une clé du catalogue : une clé qu'il ne connait pas rend la culture à son espèce, sans rien signaler. */
	public function testEveryKindIsInTheCatalog(): void {

		$kinds = array_values(array_unique(array_filter(array_merge(...array_map(fn(array $family) => array_values($family['types']), array_values(SceneLib::KINDS_BY_TAG))))));
		$reds = array_filter(array_map(fn(array $tints) => $tints['red'] ?? NULL, array_merge(...array_column(SceneLib::KINDS_BY_TAG, 'tints'))));
		$plains = array_column(SceneLib::KINDS_BY_TAG, 'plain');

		$this->assertEquals([], array_values(array_diff($plains, array_keys(SceneLib::KINDS_BY_TAG))), 'une espèce qu\'une couleur suffit à distinguer se nomme elle-même');

		$this->assertTrue(count($kinds) > 0 and count($reds) > 0, 'des sortes et une teinte rouge sont à chercher au catalogue');
		$this->assertEquals([], array_values(array_diff(array_keys($reds), $kinds, $plains)), 'une teinte rouge est celle d\'une sorte ou de l\'espèce');

		$drawn = $this->getDrawn(array_map(fn(string $slug) => [$slug, 'Espèce hors du catalogue'], [...$kinds, ...array_values($reds), ...array_keys(SceneLib::KINDS_BY_TAG)]));

		if($drawn === NULL) {
			return;
		}

		foreach([...$kinds, ...array_keys(SceneLib::KINDS_BY_TAG)] as $kind) {
			$this->assertEquals([$kind, NULL], array_slice($drawn[$kind] ?? [], 0, 2), 'la sorte « '.$kind.' » a son espèce au catalogue (base/scene/model/species.json)');
		}

		foreach($reds as $kind => $red) {

			[$slug, $base, $color] = $drawn[$red] ?? [NULL, NULL, '#000000'];

			// Un légume qui porte ses fruits a une entrée du catalogue par couleur, les autres un alias qui repeint leur espèce
			$this->assertEquals([$red, in_array($kind, self::FRUITED, TRUE) ? NULL : $kind], [$slug, $base], 'la teinte rouge de « '.$kind.' » est au catalogue (base/scene/model/species.json ou alias.json), servie par son slug (byFqn, base/scene/static/js/species.js)');

			$this->assertTrue($this->isRed($color), 'la couleur « '.$color.' » de « '.$red.' » est un rouge');

		}

	}

	/**
	 * Ce que le catalogue rend de chaque `[fqn, nom d'espèce]`, `[fqn, sinon nom => [slug, slug de l'espèce repeinte, couleur]]`, NULL
	 * quand node ne se lance pas.
	 */
	private function getDrawn(array $plants): ?array {

		return $this->evalNode('
			(async () => {

				const { readFileSync } = await import("node:fs");
				const { sceneCreateSpecies } = await import("data:text/javascript," + encodeURIComponent(readFileSync('.json_encode(LIME_DIRECTORY.'/base/scene/static/js/species.js').', "utf8")));

				const [species, alias] = ["species", "alias"].map(file => JSON.parse(readFileSync('.json_encode(LIME_DIRECTORY.'/base/scene/model/').' + file + ".json", "utf8")));
				const catalog = sceneCreateSpecies({ species, alias });

				process.stdout.write(JSON.stringify(Object.fromEntries('.json_encode($plants).'.map(([fqn, name]) => {
					const entry = catalog.get(fqn, name);
					return [fqn ?? name, [entry?.slug ?? null, entry?.base?.slug ?? null, entry?.color ?? "#000000"]];
				}))));

			})();
		');

	}

	/** La famille où l'oeil range une couleur : un blanc cassé reste blanc, un rose est un rouge, un rouge ou un orange sombre est un brun. */
	private function getColorFamily(string $color): string {

		[$red, $green, $blue] = array_map(hexdec(...), str_split($color, 2));

		$most = max($red, $green, $blue);
		$spread = $most - min($red, $green, $blue);

		if($most > 200 and $spread < 60) {
			return 'white';
		}

		if($spread === 0) {
			return 'other';
		}

		$hue = match($most) {
			$red => 60 * ($green - $blue) / $spread,
			$green => 120 + 60 * ($blue - $red) / $spread,
			$blue => 240 + 60 * ($red - $green) / $spread
		};

		$step = (int)floor(fmod($hue + 360, 360) / 15);

		if($most < 128 and $step <= 1) {
			return 'brown';
		}

		return match($step) {
			0, 22, 23 => 'red',
			1 => 'orange',
			2, 3 => 'yellow',
			16, 17, 18, 19, 20, 21 => 'purple',
			default => 'other'
		};

	}

	private function isRed(string $color): bool {

		[$r, $g, $b] = sscanf($color, '#%02x%02x%02x');

		return ($r > $g and $r > $b);

	}

}
?>
