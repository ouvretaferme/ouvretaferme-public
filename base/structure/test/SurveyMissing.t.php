<?php
namespace structure;

/**
 * Les gestes de « Qu'est-ce qui manque le plus au logiciel aujourd'hui ? », dans l'enquête des structures abonnées. Au
 * téléphone, leur nom se masque à l'œil et leur icône reste : le nom est donc le seul texte qu'un lecteur d'écran y lit,
 * sur les lignes servies comme sur celle que « Ajouter une ligne » copie.
 *
 * La largeur du champ se juge dans Chrome. Tout est posé en mémoire, sans base.
 *
 * Lancement : dev/test package=structure file=SurveyMissing
 */
class SurveyMissingTest extends \Test {

	public function testEachLineNamesItsGestures(): void {

		$eStructure = StructureLib::getById(FixtureLib::F1);

		if($this->assertDecorPresent($eStructure->notEmpty(), 'la structure F1') === FALSE) {
			return;
		}

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.new SurveyUi()->create(new Survey(), $eStructure), LIBXML_NOERROR);

		$gestures = [
			'StructureSurvey.upMissing(this)' => 'Monter',
			'StructureSurvey.removeMissing(this)' => 'Retirer',
		];

		$rows = iterator_to_array($document->querySelectorAll('#structure-survey-missing > [data-missing]'), FALSE);

		$this->assertEquals(array_fill(0, 3, $gestures), array_map($this->getGestures(...), $rows), 'trois lignes vides, chacune avec ses deux gestes nommés');

		// Le contenu d'un <template> ne fait pas partie de la page tant que le script ne l'a pas copié
		$template = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$document->querySelector('#structure-survey-missing-template')->innerHTML, LIBXML_NOERROR);

		$this->assertEquals([$gestures], array_map($this->getGestures(...), iterator_to_array($template->querySelectorAll('[data-missing]'), FALSE)), 'la ligne ajoutée a les mêmes');

	}

	/** Ce que chaque geste d'une ligne appelle, avec le nom que lit un lecteur d'écran. */
	private function getGestures(\Dom\Element $row): array {

		$gestures = [];

		foreach($row->querySelectorAll('[onclick]') as $gesture) {

			// Un élément retiré de la page l'est aussi de ce qu'un lecteur d'écran annonce
			foreach($gesture->querySelectorAll('.hide, [class*="hide-"], [hidden]') as $node) {
				$node->remove();
			}

			$gestures[$gesture->getAttribute('onclick')] = trim(preg_replace('/\s+/u', ' ', $gesture->textContent));

		}

		return $gestures;

	}

}
?>
