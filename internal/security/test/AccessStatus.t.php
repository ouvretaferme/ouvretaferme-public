<?php
namespace security;

/**
 * La réponse d'un événement d'accès écrite en toutes lettres sur la carte du téléphone, qui n'a pas la bulle du picto :
 * chaque code que le journal porte a son nom, sauf une réponse normale, qui n'en appelle pas.
 *
 * Lancement : dev/test package=security file=AccessStatus
 */
class AccessStatusTest extends \Test {

	public function testEveryAnswerHasItsName(): void {

		$names = [
			301 => 'Redirection',
			399 => 'Redirection',
			400 => 'Requête invalide',
			401 => 'Accès refusé',
			403 => 'Accès refusé',
			404 => 'Page introuvable',
			410 => 'Page introuvable',
			429 => 'Limite de débit dépassée',
			444 => 'Refusée par Nginx avant PHP',
			499 => 'Client parti avant la réponse',
			500 => 'Erreur du serveur',
			503 => 'Erreur du serveur',
		];

		foreach($names as $status => $name) {
			$this->assertEquals($name, $this->getName($status), 'la réponse '.$status);
		}

		$this->assertEquals('', $this->getName(200), 'une réponse normale n\'a pas de nom à donner');

	}

	/**
	 * La carte du téléphone dit d'où vient l'événement, ce qu'il visait, puis combien de fois et avec quelle réponse. Les
	 * mêmes cellules font les colonnes du bureau, où le nom de la réponse est dans la légende du picto.
	 */
	public function testCardSaysTheAnswer(): void {

		$this->assertEquals(['192.0.2.1', 'zz.test', '/zz-secret', '3 en 404 · Page introuvable'], $this->getCells(404, 'table-only'), 'le code et son nom');
		$this->assertEquals(['192.0.2.1', 'zz.test', '/zz-secret', '3 en 200'], $this->getCells(200, 'table-only'), 'une réponse normale garde son code seul');
		$this->assertEquals(['192.0.2.1', 'zz.test', '/zz-secret', '3 en 404'], $this->getCells(404, 'card-only'), 'le bureau a les mêmes valeurs, et le picto');

	}

	/**
	 * Le texte des cellules qui suivent l'heure et l'événement, sans ce que `util-table-stack-<$hidden>` masque
	 */
	private function getCells(int $status, string $hidden): array {

		$eAccessEvent = new AccessEvent([
			'type' => AccessEvent::SENSITIVE,
			'ip' => '192.0.2.1',
			'host' => 'zz.test',
			'hosts' => 1,
			'path' => '/zz-secret',
			'status' => $status,
			'hour' => '2026-12-23 04:00:00',
			'count' => 3,
		]);

		preg_match('/<tbody>(.*?)<\/tbody>/s', new AccessEventUi()->getCollection(new \Collection([$eAccessEvent]), TRUE), $matches);

		$h = preg_replace('/<(td|span) class="[^"]*util-table-stack-'.$hidden.'[^"]*">.*?<\/\1>/s', '', $matches[1]);

		preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $h, $cells);

		return array_values(array_filter(array_map(strip_tags(...), array_slice($cells[1], 2))));

	}

	private function getName(int $status): string {
		return \Closure::bind(fn() => new AccessEventUi()->getStatus($status)[1], NULL, AccessEventUi::class)();
	}

}
?>
