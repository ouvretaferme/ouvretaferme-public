<?php
namespace design;

/**
 * Au téléphone, le total d'un tableau qui compare deux années (util-table-compare-years) garde en gras la valeur du
 * moment et l'écart, et laisse la valeur d'avant sans gras. Sans util-table-compare-years, la seconde valeur est une autre
 * mesure et garde le gras du total. À l'ordinateur, tout le total est en gras.
 *
 * La graisse se calcule sur l'exemple de la page `/design/`, par les règles de `reboot.css` et de `component.css` qui
 * valent à chaque largeur : la plus spécifique l'emporte, puis la dernière écrite, et une cellule sans règle hérite de
 * son rang. Le raccourci `font`, les pseudo-éléments et les feuilles de package ne sont pas lus.
 *
 * Lancement : dev/test package=design file=CompareTotal
 */
class CompareTotalTest extends \Test {

	const SHEETS = ['reboot', 'component'];

	const PHONE = ['valeur' => 'bold', 'valeur d\'avant' => 'normal', 'écart' => 'bold', 'écart sans pastille' => 'bold'];

	const DESKTOP = ['valeur' => 'bold', 'valeur d\'avant' => 'bold', 'écart' => 'bold', 'écart sans pastille' => 'bold'];

	private array $rules = [];

	public function setUp(): void {

		$this->rules = [];

		foreach(self::SHEETS as $sheet) {

			foreach(\dev\CssLib::parseRules(file_get_contents(LIME_DIRECTORY.'/main/main/static/css/'.$sheet.'.css')) as $rule) {

				$weights = array_column(array_filter($rule['declarations'], fn(array $declaration) => $declaration[0] === 'font-weight'), 1);

				if($weights === []) {
					continue;
				}

				foreach($rule['selectors'] as $selector) {
					if(preg_match('/::|:(before|after)\b/', $selector) === 0) {
						$this->rules[] = ['selector' => $selector, 'media' => $rule['media'], 'weight' => end($weights), 'specificity' => SocleLib::getSpecificity($selector)];
					}
				}

			}

		}

	}

	public function testPhone(): void {

		$total = $this->getTotal();

		foreach([360, 383, 384, 767] as $width) {
			$this->assertEquals(self::PHONE, $this->getWeights($total, $width), 'le total à '.$width.' px');
		}

		$this->assertEquals(self::DESKTOP, $this->getWeights($total, 768), 'à 768 px, le tableau du bureau garde son gras partout');

	}

	public function testTablet(): void {

		$total = $this->getTotal();
		$total->closest('table')->classList->add('util-table-stack-md-down');

		foreach([360, 768, 991] as $width) {
			$this->assertEquals(self::PHONE, $this->getWeights($total, $width), 'le total d\'une liste gardée en cartes jusqu\'à 991 px, à '.$width.' px');
		}

		$this->assertEquals(self::DESKTOP, $this->getWeights($total, 992), 'à 992 px, le tableau du bureau garde son gras partout');

	}

	/** Sans année d'avant, la seconde valeur est une autre mesure, comme le rendement sous la récolte d'un rapport. */
	public function testOtherMeasure(): void {

		$total = $this->getTotal();
		$classes = $total->closest('table')->classList;
		$classes->remove('util-table-compare-years');

		$this->assertEquals(self::DESKTOP, $this->getWeights($total, 360), 'le total garde sa seconde valeur en gras à 360 px');

		$classes->add('util-table-stack-md-down');

		$this->assertEquals(self::DESKTOP, $this->getWeights($total, 800), 'et à 800 px, dans une liste gardée en cartes');

	}

	/** Un sous-total dont chaque cellule porte son gras, comme celui des classes de comptes du compte de résultat. */
	public function testBoldCells(): void {

		$row = $this->getTotal();
		$row->classList->remove('tr-bold');

		foreach($row->children as $cell) {
			$cell->classList->add('td-bold');
		}

		$before = $row->querySelector('.util-table-compare-before');

		$this->assertEquals('normal', $this->getWeight($before, 360), 'la valeur d\'avant au téléphone');
		$this->assertEquals('bold', $this->getWeight($before, 768), 'et à l\'ordinateur');

	}

	/** Le rang de total de l'exemple, où s'ajoute l'écart que les soldes écrivent sans pastille, « n.s. ». */
	private function getTotal(): \Dom\Element {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.new DesignUi()->limeTableCompare(), LIBXML_NOERROR);
		$total = $document->querySelector('.util-table-compare-years > tbody > .tr-bold');

		$gap = $document->createElement('span');
		$gap->className = 'util-table-stack-card-only';
		$gap->textContent = 'n.s.';
		$total->querySelector('.util-table-compare-before')->append($gap);

		return $total;

	}

	private function getWeights(\Dom\Element $total, int $width): array {

		return array_map(fn(string $selector) => $this->getWeight($total->querySelector($selector), $width), [
			'valeur' => '.util-table-stack-action-text',
			'valeur d\'avant' => '.util-table-compare-before',
			'écart' => '.util-table-compare-before > .util-variation',
			'écart sans pastille' => '.util-table-compare-before > .util-table-stack-card-only',
		]);

	}

	private function getWeight(\Dom\Element $element, int $width): string {

		for($node = $element; $node instanceof \Dom\Element; $node = $node->parentElement) {

			$winner = NULL;

			foreach($this->rules as $rule) {
				if(
					self::isActive($rule['media'], $width) and
					($winner === NULL or $rule['specificity'] >= $winner['specificity']) and
					$node->matches($rule['selector'])
				) {
					$winner = $rule;
				}
			}

			if($winner !== NULL and $winner['weight'] !== 'inherit') {
				return $winner['weight'];
			}

		}

		return 'normal';

	}

	/** Une condition autre qu'une largeur minimale ou sa négation, l'impression par exemple, ne vaut pas à l'écran. */
	private static function isActive(string $media, int $width): bool {

		foreach(array_filter(array_map(trim(...), explode('@media', $media))) as $condition) {

			if(preg_match('/^(not all and )?\(min-width: (\d+)px\)$/', $condition, $match) !== 1) {
				return FALSE;
			}

			if(($width >= (int)$match[2]) === ($match[1] !== '')) {
				return FALSE;
			}

		}

		return TRUE;

	}

}
?>
