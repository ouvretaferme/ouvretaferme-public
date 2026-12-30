<?php
namespace api;

/**
 * Le tableau des droits d'une demande d'accès à l'API : celui que le demandeur coche (`getForm()`), et celui que
 * l'équipe accorde (`decide()`). Le premier se lit en rangs au téléphone, avec la phrase de consentement de chaque
 * droit ; le second montre toujours la raison du demandeur.
 *
 * Le demandeur et sa demande sont en mémoire : rien n'est écrit en base. La mise en forme au téléphone est du CSS, qu'un
 * test ne voit pas.
 *
 * Lancement : dev/test package=api file=ClientRequestForm
 */
class ClientRequestFormTest extends \Test {

	private \user\User $eUser;

	public function setUp(): void {

		$this->eUser = new \user\User([
			'id' => 0,
			'firstName' => 'Lou',
			'lastName' => 'Bernard',
			'email' => 'lou.bernard@example.org',
		]);

	}

	/**
	 * Un rang par usage, trouvé par la valeur de ses cases : les titres du tableau, le nom du droit, les cellules du
	 * rang et le texte de chacun de ses boutons. `$property` est celle dont le tableau montre les erreurs.
	 *
	 * @return array<string, array{titles: string[], label: string, cells: \Dom\Element[], buttons: string[], text: string}>
	 */
	private function getRows(string $html, string $property): array {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);
		$getTexts = fn(\Dom\NodeList $nodes) => array_map(fn(\Dom\Element $node) => trim($node->textContent), iterator_to_array($nodes));

		$rows = [];

		foreach($document->querySelectorAll('[data-wrapper="'.$property.'"] table') as $table) {

			foreach($table->querySelectorAll('tbody tr') as $row) {

				$usage = strtok($row->querySelector('input[type="checkbox"]')->getAttribute('value'), ':');

				$rows[$usage] = [
					'titles' => $getTexts($table->querySelectorAll('thead th')),
					'label' => trim($row->querySelector('b')->textContent),
					'cells' => iterator_to_array($row->querySelectorAll('td')),
					'buttons' => $getTexts($row->querySelectorAll('button')),
					'text' => $row->textContent,
				];

			}

		}

		return $rows;

	}

	/**
	 * La case posée sous un titre, `NULL` quand le rang n'en a pas : le champ et la valeur qu'elle envoie, si elle est
	 * cochée, et le nom que lit un lecteur d'écran.
	 *
	 * @return ?array{string, string, bool, string}
	 */
	private function getCheckboxUnder(array $row, string $title): ?array {

		$position = array_search($title, $row['titles'], TRUE);

		$this->assertTrue($position !== FALSE, 'le tableau a sa colonne « '.$title.' »');

		$checkbox = $row['cells'][$position]->querySelector('input[type="checkbox"]');

		if($checkbox === NULL) {
			return NULL;
		}

		return [$checkbox->getAttribute('name'), $checkbox->getAttribute('value'), $checkbox->hasAttribute('checked'), trim($checkbox->closest('label')->textContent)];

	}

	private function getRowsRequested(): array {

		$e = new ClientRequest([
			'user' => $this->eUser,
			'organization' => NULL,
			'appName' => NULL,
			'description' => NULL,
			'website' => NULL,
			'privacyUrl' => NULL,
			'redirectUris' => [],
		]);

		return $this->getRows(new ClientRequestUi()->getForm($e, ClientRequestLib::getUsagesByDomain($this->eUser)), 'cClientRequestScope');

	}

	/**
	 * Au téléphone, une cellule vide disparait du rang et la case suivante prend sa place, sous le titre de sa
	 * voisine. Un droit qui ne s'écrit pas garde donc une cellule pleine sous « Écriture ».
	 */
	public function testRightWithoutWriteKeepsItsColumns(): void {

		$rows = $this->getRowsRequested();

		$this->assertEquals(['cClientRequestScope[]', 'production.tasks:read', FALSE, 'Lecture, Interventions'], $this->getCheckboxUnder($rows['production.tasks'], 'Lecture'), 'témoin, la lecture des interventions sous « Lecture »');
		$this->assertEquals(['cClientRequestScope[]', 'production.tasks:write', FALSE, 'Écriture, Interventions'], $this->getCheckboxUnder($rows['production.tasks'], 'Écriture'), 'témoin, leur écriture sous « Écriture »');

		$this->assertEquals(['cClientRequestScope[]', 'production.reference:read', FALSE, 'Lecture, Référentiels'], $this->getCheckboxUnder($rows['production.reference'], 'Lecture'), 'la lecture des référentiels sous « Lecture »');
		$this->assertEquals(NULL, $this->getCheckboxUnder($rows['production.reference'], 'Écriture'), 'et rien à cocher sous « Écriture »');

		foreach($rows as $usage => $row) {
			$this->assertEquals(count($row['titles']), count($row['cells']), $usage.', une cellule par titre');
			$this->assertEquals([], array_keys(array_filter($row['cells'], fn(\Dom\Element $cell) => $cell->hasChildNodes() === FALSE)), $usage.', aucune cellule vide');
		}

	}

	/** La phrase que les structures liront reste dans la page, dans le rang de son droit, à côté d'un bouton qui nomme ce droit. */
	public function testConsequenceStaysUnderItsRight(): void {

		$rows = $this->getRowsRequested();

		$this->assertEquals(['Interventions', 'Référentiels'], [$rows['production.tasks']['label'], $rows['production.reference']['label']], 'le nom de chaque droit');

		$this->assertTrue(str_contains($rows['production.tasks']['text'], 'pourra lire les interventions'), 'la phrase des interventions dans leur rang');
		$this->assertTrue(str_contains($rows['production.reference']['text'], 'pourra lire le catalogue des aides agricoles'), 'celle des référentiels dans le leur');
		$this->assertFalse(str_contains($rows['production.reference']['text'], 'pourra lire les interventions'), 'et pas celle d\'un autre droit');

		foreach($rows as $usage => $row) {
			$this->assertTrue(str_contains($row['text'], ' pourra lire'), $usage.', une phrase de consentement');
			$this->assertEquals(1, count($row['buttons']), $usage.', un seul bouton');
			$this->assertTrue(str_ends_with($row['buttons'][0] ?? '', ' '.$row['label']), $usage.', un bouton qui nomme son droit');
		}

	}

	/** L'équipe décide sur la raison du demandeur : chaque droit demandé la montre, sa case cochée, sans rien à déplier ni colonne de plus. */
	public function testDecisionShowsTheReasons(): void {

		$e = new ClientRequest([
			'id' => 0,
			'user' => $this->eUser,
			'organization' => NULL,
			'appName' => 'Carnet de maraîchage',
			'website' => 'https://carnet.example.org',
			'usagesRequested' => [
				'production' => [
					'production.tasks' => ['read', 'write'],
					'production.reference' => ['read'],
				],
			],
			'reasons' => [
				'production.tasks' => 'Créer les interventions depuis le champ.',
				'production.reference' => 'Proposer les produits autorisés.',
			],
			'redirectUrisForeign' => [],
			'siteHost' => 'carnet.example.org',
			'cClientPrevious' => new \Collection(),
			'requesterGone' => FALSE,
		]);

		$rows = $this->getRows(new ClientRequestUi()->decide($e)->body, 'cScope');

		$this->assertEquals(['production.tasks', 'production.reference'], array_keys($rows), 'les seuls droits demandés');
		$this->assertTrue(str_contains($rows['production.tasks']['text'], 'Créer les interventions depuis le champ.'), 'la raison des interventions dans leur rang');
		$this->assertTrue(str_contains($rows['production.reference']['text'], 'Proposer les produits autorisés.'), 'celle des référentiels dans le leur');

		$this->assertEquals(['cScope[]', 'production.tasks:write', TRUE, 'Écriture, Interventions'], $this->getCheckboxUnder($rows['production.tasks'], 'Écriture'), 'l\'écriture demandée sous « Écriture »');
		$this->assertEquals(['cScope[]', 'production.reference:read', TRUE, 'Lecture, Référentiels'], $this->getCheckboxUnder($rows['production.reference'], 'Lecture'), 'la lecture demandée sous « Lecture »');
		$this->assertEquals(NULL, $this->getCheckboxUnder($rows['production.reference'], 'Écriture'), 'et rien à accorder sous « Écriture » quand elle n\'est pas demandée');

		foreach($rows as $usage => $row) {
			$this->assertEquals(['Droit', 'Lecture', 'Écriture'], $row['titles'], $usage.', trois colonnes');
			$this->assertEquals(3, count($row['cells']), $usage.', trois cellules');
			$this->assertEquals([], $row['buttons'], $usage.', rien à déplier');
			$this->assertFalse(str_contains($row['text'], ' pourra lire'), $usage.', la raison et non la phrase de consentement');
		}

	}

}
?>
