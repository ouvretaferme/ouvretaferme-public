<?php
namespace securing;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Le journal d'activité au téléphone : l'action en tête de chaque rang, sa date au bout, et dessous le module et l'auteur
 * au seul rang où ils changent. Au bureau, chaque rang garde ses quatre colonnes.
 *
 * Le rendu à 360 px se juge dans Chrome : aucun cas ne le lit. Tout est posé en mémoire, sans base.
 *
 * Lancement : dev/test package=securing file=PhoneLog
 */
class PhoneLogTest extends \Test {

	use \main\PhoneFixture;

	/**
	 * Cinq actions : la deuxième répète le module et l'auteur, la troisième ne change que l'auteur, la quatrième que le
	 * module, et la dernière revient au premier couple, qu'il faut relire. L'auteur vide est une tâche automatique.
	 */
	private const array LOGS = [
		[Log::ACCOUNTING, 1, '2026-12-24 10:00:03', 'Modification du compte 401000'],
		[Log::ACCOUNTING, 1, '2026-12-23 09:15:00', 'Suppression du justificatif facture.pdf'],
		[Log::ACCOUNTING, NULL, '2026-12-22 08:30:41', 'Import du relevé'],
		[Log::SELLING, NULL, '2026-12-21 07:45:12', 'Ajout de la caisse Marché'],
		[Log::ACCOUNTING, 1, '2026-12-20 06:00:59', 'Ouverture de l\'exercice'],
	];

	public function testTheDesktopKeepsEachColumn(): void {

		$this->assertEquals([
			['Gestion', '24/12/2026 à 10:00:03', 'Camille Rousselot', 'Modification du compte 401000'],
			['Gestion', '23/12/2026 à 09:15:00', 'Camille Rousselot', 'Suppression du justificatif facture.pdf'],
			['Gestion', '22/12/2026 à 08:30:41', 'Automatique', 'Import du relevé'],
			['Commercialisation', '21/12/2026 à 07:45:12', 'Automatique', 'Ajout de la caisse Marché'],
			['Gestion', '20/12/2026 à 06:00:59', 'Camille Rousselot', 'Ouverture de l\'exercice'],
		], $this->getRows($this->getServedDocument($this->getHtml())), 'le module, la date, l\'auteur et l\'action, à chaque rang');

	}

	public function testThePhoneReadsAModuleAndAnAuthorWhereTheyChange(): void {

		$this->assertEquals([
			['Gestion', '24/12/2026 à 10:00:03', 'Camille Rousselot', 'Modification du compte 401000'],
			['23/12/2026 à 09:15:00', 'Suppression du justificatif facture.pdf'],
			['22/12/2026 à 08:30:41', 'Automatique', 'Import du relevé'],
			['Commercialisation', '21/12/2026 à 07:45:12', 'Ajout de la caisse Marché'],
			['Gestion', '20/12/2026 à 06:00:59', 'Camille Rousselot', 'Ouverture de l\'exercice'],
		], $this->getRows($this->getPhoneDocument($this->getHtml())), 'le module et l\'auteur au premier rang, puis au rang où chacun change');

	}

	private function getHtml(): string {
		return new LogUi()->getList($this->getLogs(), 0, count(self::LOGS));
	}

	private function getLogs(): \Collection {

		$eUser = new \user\User([
			'id' => 1,
			'firstName' => 'Camille',
			'lastName' => 'Rousselot',
			'visibility' => \user\User::PUBLIC,
			'vignette' => NULL,
		]);

		$cLog = new \Collection();

		foreach(self::LOGS as $key => [$module, $user, $doneAt, $comment]) {

			$cLog[] = new Log([
				'id' => $key + 1,
				'module' => $module,
				'event' => 'test',
				'doneAt' => $doneAt,
				'doneBy' => ($user === NULL) ? new \user\User() : $eUser,
				'data' => NULL,
				'comment' => $comment,
			]);

		}

		return $cLog;

	}

	/** Le texte de chaque cellule de chaque rang, dans l'ordre des colonnes du bureau. */
	private function getRows(\Dom\HTMLDocument $document): array {

		return array_map(
			fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('td'), FALSE)),
			iterator_to_array($document->querySelectorAll('tbody > tr'), FALSE)
		);

	}

}
?>
