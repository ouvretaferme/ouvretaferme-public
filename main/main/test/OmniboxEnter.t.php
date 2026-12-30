<?php
namespace main;

require_once __DIR__.'/OmniboxFixture.php';

/**
 * Entrée dans une recherche, et la sortie de son plein écran au doigt : un champ vide ne pose aucun critère, le libellé
 * entier d'un choix `exact` passe avant le texte, et l'espace libre sous la liste referme la recherche.
 *
 * Lancement : dev/test package=main file=OmniboxEnter
 */
class OmniboxEnterTest extends \Test {

	use OmniboxFixture;

	private const string URL = '/liste';

	private function getHtml(bool $exact = FALSE, array $search = []): string {

		return OmniboxUi::getFromSearch(new \Search($search), [
			['name' => 'name', 'group' => 'Nom', 'text' => 'Nom contenant {value}'],
			['name' => 'offer', 'group' => 'Offre', 'values' => ['expert' => 'Expert', 'late' => 'Expert à échéance', 'gestion' => 'Gestion d\'été'], 'exact' => $exact, 'chips' => TRUE],
		], self::URL, folded: FALSE);

	}

	/** Une espace s'efface du texte tapé comme de la ligne qui le reprend : le champ se lit vide. */
	public function testEmptyFieldTakesNothing(): void {

		$results = $this->typeOmnibox($this->getHtml(), ['', ' ', 'expert']);

		foreach([0 => 'un champ vide', 1 => 'une espace'] as $position => $case) {
			$this->assertEquals(['Expert', 'Expert à échéance', 'Gestion d\'été'], array_keys($results[$position]['lines'] ?? []), $case.' montre les choix');
			$this->assertEquals(NULL, $results[$position]['taken'] ?? NULL, $case.' ne pose aucun critère à Entrée');
			$this->assertEquals(NULL, $results[$position]['marked'] ?? NULL, $case.' ne marque aucune ligne, Entrée n\'en prenant pas');
		}

		$this->assertEquals(self::URL.'?name=expert', $results[2]['taken'] ?? NULL, 'le même champ, un texte tapé, prend sa première ligne');
		$this->assertEquals('Nom contenant expert', $results[2]['marked'] ?? NULL, 'la ligne prise est la ligne marquée');

	}

	/** Le groupe capturant d'un motif borne ce que le texte tapé cherche ; un motif sans groupe le garde entier. */
	public function testACapturedPartIsTheValue(): void {

		$html = OmniboxUi::getFromSearch(new \Search(), [
			['name' => 'id', 'group' => 'Numéro', 'text' => 'Vente n° {value}', 'pattern' => '^#?([0-9]+)$'],
			['name' => 'code', 'group' => 'Code', 'text' => 'Code {value}', 'pattern' => '^#[0-9a-z]+$'],
		], self::URL, folded: FALSE);

		$results = $this->typeOmnibox($html, ['#42', '42', '#4z']);

		$this->assertEquals([['Vente n° 42', 'Code #42'], ['Vente n° 42'], ['Code #4z']], array_map(fn(array $result) => array_keys($result['lines']), $results));
		$this->assertEquals([self::URL.'?id=42', self::URL.'?id=42', self::URL.'?code=%234z'], array_column($results, 'taken'));

	}

	/** Le champ de saisie conclut sa phrase par une ligne qui vient sans rien taper. */
	public function testExplicitChipsKeepEnterOnAnEmptyField(): void {

		$html = OmniboxUi::get(suggestions: [
			['group' => 'Précision', 'label' => 'Une heure', 'url' => self::URL.'?hour=1'],
			['group' => 'Suite', 'label' => 'Enregistrer', 'url' => self::URL.'?save=1'],
		], chips: ['Précision'], chipsExplicit: TRUE);

		$results = $this->typeOmnibox($html, ['']);

		$this->assertEquals(self::URL.'?save=1', $results[0]['taken'] ?? NULL, 'Entrée prend la ligne, pas la puce qui la précède');

	}

	public function testExactLabelComesBeforeTheText(): void {

		$texts = ['expert', 'EXPERT ', 'gestion d\'ete', 'exper', 'expert a'];

		$this->assertEquals([
			self::URL.'?offer=expert',
			self::URL.'?offer=expert',
			self::URL.'?offer=gestion',
			self::URL.'?name=exper',
			self::URL.'?name='.rawurlencode('expert a'),
		], array_column($this->typeOmnibox($this->getHtml(exact: TRUE), $texts), 'taken'), 'le libellé entier, sans ses accents ni ses majuscules, passe devant ; un début reste un texte');

		$this->assertEquals([self::URL.'?name=expert'], array_column($this->typeOmnibox($this->getHtml(), ['expert']), 'taken'), 'sans `exact`, le texte garde la première place');

	}

	/** Un choix d'une seule largeur n'est ni proposé ni pris par Entrée à l'autre, et son jeton posé se lit partout. */
	public function testAChoiceOfOneScreen(): void {

		$html = OmniboxUi::get(suggestions: [
			['group' => 'Montants', 'label' => 'Brut du téléphone', 'screen' => 'phone', 'url' => self::URL.'?phone=1'],
			['group' => 'Montants', 'label' => 'Brut du bureau', 'screen' => 'desktop', 'url' => self::URL.'?desktop=1'],
			['group' => 'Vue', 'label' => 'Brut partout', 'url' => self::URL.'?all=1'],
		], tokens: [['group' => 'Montants', 'label' => 'Net du téléphone', 'value' => 'net', 'screen' => 'phone', 'url' => self::URL]]);

		foreach([[FALSE, 'Brut du bureau', '?desktop=1'], [TRUE, 'Brut du téléphone', '?phone=1']] as [$isPhone, $label, $url]) {

			$results = $this->typeOmnibox($html, ['', 'brut'], $isPhone);

			$this->assertEquals([[$label, 'Brut partout'], [$label, 'Brut partout']], array_map(fn(array $result) => array_keys($result['lines']), $results), 'les choix de cette largeur et ceux des deux');
			$this->assertEquals([$label, self::URL.$url], [$results[1]['marked'] ?? NULL, $results[1]['taken'] ?? NULL], 'Entrée ne prend pas le choix de l\'autre largeur');

		}

		$this->assertTrue(str_contains($html, 'Net du téléphone'), 'le jeton posé est servi à toutes les largeurs');

	}

	/** Le choix retenu se retire par son geste : Entrée sur son nom cherche le texte. */
	public function testExactLabelOfTheRetainedChoice(): void {

		$results = $this->typeOmnibox($this->getHtml(exact: TRUE, search: ['offer' => 'expert']), ['expert']);

		$this->assertEquals(self::URL.'?offer=expert&name=expert', $results[0]['taken'] ?? NULL, 'Entrée ne retire pas l\'offre retenue');

	}

	/**
	 * Le doigt qui ouvre la recherche part du champ, et se relâche sur l'espace que l'ouverture met dessous : ce clic-là ne
	 * la referme pas.
	 */
	public function testFreeSpaceClosesTheFullscreen(): void {

		$touches = [
			'sous la liste' => ['.util-omnibox', 400, '.util-omnibox', 400, TRUE],
			'sous la liste, au bord de l\'écran' => ['.util-omnibox-wrapper', 400, '.util-omnibox-wrapper', 400, TRUE],
			'à côté de la liste, au bord de l\'écran' => ['.util-omnibox-wrapper', 200, '.util-omnibox-wrapper', 200, TRUE],
			'au-dessus du champ, au bord de l\'écran' => ['.util-omnibox-wrapper', 5, '.util-omnibox-wrapper', 5, TRUE],
			'sous le champ, liste fermée' => ['.util-omnibox', 200, '.util-omnibox', 200, FALSE],
			'entre le champ et la liste' => ['.util-omnibox', 66, '.util-omnibox', 66, TRUE],
			'le champ' => ['.util-omnibox-field', 40, '.util-omnibox-field', 40, TRUE],
			'la liste' => ['.util-omnibox-list', 200, '.util-omnibox-list', 200, TRUE],
			'du champ vers l\'espace libre' => ['.util-omnibox-input', 40, '.util-omnibox', 400, TRUE],
			'de la liste vers l\'espace libre' => ['.util-omnibox-list', 200, '.util-omnibox', 400, TRUE],
		];

		$this->assertEquals([
			'sous la liste' => 'se ferme',
			'sous la liste, au bord de l\'écran' => 'se ferme',
			'à côté de la liste, au bord de l\'écran' => 'se ferme',
			'au-dessus du champ, au bord de l\'écran' => 'se ferme',
			'sous le champ, liste fermée' => 'se ferme',
			'entre le champ et la liste' => 'reste',
			'le champ' => 'reste',
			'la liste' => 'reste',
			'du champ vers l\'espace libre' => 'reste',
			'de la liste vers l\'espace libre' => 'reste',
		], $this->touchOmnibox($this->getHtml(), $touches), 'seul l\'espace libre referme, touché du début à la fin');

	}

	/** Repliée, la recherche d'une tête d'écran porte son champ et sa liste dans une boite de plus. */
	public function testFreeSpaceOfAFoldedSearch(): void {

		$html = OmniboxUi::getFromSearch(new \Search(['name' => 'dupont']), [['name' => 'name', 'group' => 'Nom', 'text' => 'Nom contenant {value}']], self::URL);

		$this->assertEquals(['la boite du champ' => 'se ferme', 'la recherche' => 'se ferme', 'la rangée des jetons' => 'reste'], $this->touchOmnibox($html, [
			'la boite du champ' => ['.util-omnibox-main', 400, '.util-omnibox-main', 400, TRUE],
			'la recherche' => ['.util-omnibox', 400, '.util-omnibox', 400, TRUE],
			'la rangée des jetons' => ['.util-omnibox-tokens', 400, '.util-omnibox-tokens', 400, TRUE],
		]), 'l\'espace libre d\'une recherche repliée');

	}

	/** Le champ de saisie, posé en bas, garde sa sortie : le bord de l'écran, où il prévient avant de fermer. */
	public function testBottomFieldKeepsItsExit(): void {

		$html = OmniboxUi::get(suggestions: [['group' => 'Suite', 'label' => 'Enregistrer']], fullscreenBottom: TRUE);

		$this->assertEquals(['le bord' => 'se ferme', 'la boite' => 'reste'], $this->touchOmnibox($html, [
			'le bord' => ['.util-omnibox-wrapper', 5, '.util-omnibox-wrapper', 5, TRUE],
			'la boite' => ['.util-omnibox', 400, '.util-omnibox', 400, TRUE],
		]), 'le plein écran du bas');

	}

}
?>
