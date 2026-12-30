<?php
namespace dev;

/**
 * Les tables que le générateur écrit dans les pages des webhooks d'api-doc : le catalogue des types
 * (webhooks/events.md), l'exemple signé (webhooks/signature.md) et les valeurs de l'envoi
 * (webhooks/delivery.md). Ces pages sont rédigées à la main autour de leur table : une régénération
 * remplace la table et rien d'autre, et la page se relit à l'identique quand le code n'a pas changé.
 *
 * L'exemple de signature est relu dans la page et vérifié par WebhookSignatureLib::isSigned() : ce que
 * la documentation montre à un intégrateur est un message que le dépôt sait vérifier.
 *
 * Lancement : dev/test package=dev file=ApiDocWebhook
 */
class ApiDocWebhookTest extends \Test {

	/**
	 * Le titre que chaque table suit dans sa page, et la méthode qui l'écrit.
	 *
	 * @return array<string, \Closure>
	 */
	private function getBlocks(): array {

		return [
			'Types d\'événements' => fn(string $path) => ApiDocLib::updateWebhookEvents($path),
			'Exemple' => fn(string $path) => ApiDocLib::updateWebhookSignature($path),
			'Valeurs' => fn(string $path) => ApiDocLib::updateWebhookDelivery($path),
		];

	}

	/** La page après le passage de `$update`, sur un fichier temporaire qui porte `$content`. */
	private function update(\Closure $update, string $content): string {

		$path = tempnam(sys_get_temp_dir(), 'apidoc-');
		file_put_contents($path, $content);

		try {
			$update($path);
			return file_get_contents($path);
		} finally {
			unlink($path);
		}

	}

	private function getPage(string $title, string $after = "La prose qui suit la table.\n"): string {
		return "# Page\n\nLa prose qui précède.\n\n## ".$title."\n\n".$after."\n## Suite\n\nLa fin de la page.\n";
	}

	/**
	 * Les lignes de la table qui suit `## <title>`, sans l'en-tête ni la ligne de séparation, chaque ligne
	 * en cellules.
	 *
	 * @return string[][]
	 */
	private function getRows(string $content, string $title): array {

		$start = strpos($content, "\n## ".$title."\n");

		if($start === FALSE) {
			return [];
		}

		$lines = explode("\n", ltrim(substr($content, $start + strlen("\n## ".$title."\n")), "\n"));
		$rows = [];

		foreach($lines as $line) {

			if(str_starts_with($line, '|') === FALSE) {
				break;
			}

			$rows[] = array_map(trim(...), preg_split('/(?<!\\\\)\|/', substr($line, 1, -1)));

		}

		return array_slice($rows, 2);

	}

	/** Une cellule de code, sans ses accents graves. */
	private function getCode(string $cell): string {
		return trim($cell, '`');
	}

	public function testEventsHaveOneRowPerType(): void {

		$types = \api\WebhookLib::getTypes();
		$labels = \api\WebhookUi::getTypeLabels();
		$conditions = \api\WebhookUi::getTypeConditions();
		$scopes = \api\WebhookLib::getTypeScopes(\api\ApiSetting::getVersionLatest());

		$rows = $this->getRows($this->update($this->getBlocks()['Types d\'événements'], $this->getPage('Types d\'événements')), 'Types d\'événements');

		$this->assertEquals(array_keys($types), array_map(fn(array $row) => $this->getCode($row[0]), $rows), 'une ligne par type du catalogue, dans son ordre');

		$withoutCondition = 0;

		foreach($rows as $row) {

			$type = $this->getCode($row[0]);

			$this->assertEquals($labels[$type], $row[1], 'libellé de '.$type);
			$this->assertEquals('GET /'.$types[$type].'/{id}', $this->getCode($row[2]), 'ressource de '.$type);
			$this->assertEquals($scopes[$type], $this->getCode($row[3]), 'scope de '.$type);
			$this->assertEquals($conditions[$type] ?? '', $row[4], 'condition de '.$type);

			if(array_key_exists($type, $conditions) === FALSE) {
				$withoutCondition++;
			}

		}

		$this->assertDecorPresent($withoutCondition > 0, 'un type du catalogue sans condition, dont la case reste vide');

	}

	/**
	 * Le message de la page, relu cellule par cellule, passe la vérification sous l'heure de son envoi, et
	 * ne la passe plus sous un autre secret ni une heure plus tard : la vérification juge l'exemple, elle ne
	 * rend pas vrai sur tout.
	 */
	public function testSignatureExampleIsSigned(): void {

		$cells = [];

		foreach($this->getRows($this->update($this->getBlocks()['Exemple'], $this->getPage('Exemple')), 'Exemple') as $row) {
			$cells[$this->getCode($row[0])] = $this->getCode($row[1]);
		}

		$headers = [
			'webhook-id' => $cells['webhook-id'] ?? NULL,
			'webhook-timestamp' => $cells['webhook-timestamp'] ?? NULL,
			'webhook-signature' => $cells['webhook-signature'] ?? NULL,
		];

		$this->assertEquals(['Secret', 'webhook-id', 'webhook-timestamp', 'webhook-signature', 'Corps', 'Contenu signé'], array_keys($cells), 'le secret, les trois en-têtes, le corps et le contenu signé');
		$this->assertEquals(0, preg_match('/[A-Za-z0-9]{16,}/', $cells['Secret']), 'le secret publié ne porte aucune suite de seize caractères alphanumériques, que l\'on prendrait pour un vrai');
		$this->assertEquals($headers['webhook-id'].'.'.$headers['webhook-timestamp'].'.'.$cells['Corps'], $cells['Contenu signé'],'le contenu signé est l\'identifiant, l\'heure et le corps, joints par un point');

		// Recalculée hors de WebhookSignatureLib, comme un intégrateur le ferait : sans quoi la ligne et le générateur
		// pourraient changer ensemble de forme sans que la signature publiée se calcule encore sur elle
		$key = base64_decode(substr($cells['Secret'], strlen(\api\WebhookSignatureLib::SECRET_PREFIX)), TRUE);
		$this->assertEquals('v1,'.base64_encode(hash_hmac('sha256', $cells['Contenu signé'], $key, TRUE)), $headers['webhook-signature'], 'la signature publiée est le HMAC-SHA256 du contenu signé sous le secret décodé');

		$this->setClock(date('Y-m-d H:i:s', (int)$headers['webhook-timestamp']));

		$this->assertTrue(\api\WebhookSignatureLib::isSigned($headers, $cells['Corps'], $cells['Secret']), 'l\'exemple de la page est signé par son secret');
		$this->assertFalse(\api\WebhookSignatureLib::isSigned($headers, $cells['Corps'], \api\WebhookSignatureLib::SECRET_PREFIX.base64_encode(str_repeat('a', \api\WebhookSignatureLib::SECRET_SIZE))), 'sous un autre secret, il ne l\'est pas');

		$body = json_decode($cells['Corps'], TRUE);

		$this->assertEquals(\api\WebhookDeliveryLib::TYPE_TEST, $body['type'], 'le corps est celui d\'un message d\'essai');
		$this->assertTrue(strtotime($body['timestamp']) < (int)$headers['webhook-timestamp'], 'la date du corps précède l\'heure de l\'essai, que la page ne confond pas');

		$this->setClock(date('Y-m-d H:i:s', (int)$headers['webhook-timestamp'] + \api\WebhookSignatureLib::TOLERANCE + 1));

		$this->assertFalse(\api\WebhookSignatureLib::isSigned($headers, $cells['Corps'], $cells['Secret']), 'au-delà de la tolérance, l\'exemple ne se vérifie plus');

	}

	/** Les délais sont lus un à un, et leur durée totale en est la somme. */
	public function testDeliveryValuesAreRead(): void {

		$cells = [];

		foreach($this->getRows($this->update($this->getBlocks()['Valeurs'], $this->getPage('Valeurs')), 'Valeurs') as $row) {
			$cells[$row[0]] = $row[1];
		}

		$delays = \api\WebhookDeliveryLib::DELAYS;

		preg_match_all('/\d+/', $cells['Délais entre deux essais'] ?? '', $matches);
		$this->assertEquals($delays, array_map(intval(...), $matches[0]), 'chaque délai entre deux essais');

		preg_match('/^(\d+) h (\d{2})$/', $cells['Durée du premier au dernier essai'] ?? '', $total);
		$this->assertEquals(array_sum($delays), (int)($total[1] ?? 0) * 60 + (int)($total[2] ?? 0), 'la durée du premier au dernier essai');

		$this->assertEquals((string)\api\ApiSetting::WEBHOOK_RATE_LIMIT_MINUTE, $cells['Messages par minute et par abonnement'] ?? NULL, 'le plafond par minute');
		$this->assertEquals(\api\WebhookSignatureLib::TOLERANCE.' secondes', $cells['Écart admis sur `webhook-timestamp`'] ?? NULL, 'la tolérance, celle d\'isSigned()');

	}

	/**
	 * Chaque table remplace la précédente, garde la prose avant et après elle, et une seconde génération
	 * rend la même page.
	 */
	public function testBlocksAreReplacedAndKeepTheProse(): void {

		foreach($this->getBlocks() as $title => $update) {

			$first = $this->update($update, $this->getPage($title, "| Ancienne | table |\n|---|---|\n| périmée | ligne |\n\nLa prose qui suit la table.\n"));
			$second = $this->update($update, $first);

			$this->assertEquals($first, $second, $title.' : une seconde génération rend la même page');
			$this->assertFalse(str_contains($first, 'périmée'), $title.' : l\'ancienne table est remplacée');
			$this->assertTrue(str_starts_with($first, "# Page\n\nLa prose qui précède.\n\n## ".$title."\n\n|"), $title.' : la prose qui précède reste, la table suit le titre');
			$this->assertTrue(str_ends_with($first, " |\n\nLa prose qui suit la table.\n\n## Suite\n\nLa fin de la page.\n"), $title.' : la prose qui suit reste, après la table');
			$this->assertTrue(count($this->getRows($first, $title)) > 0, $title.' : la table porte des lignes');

			// Une table écrite dans une section vide, ce que sera la première génération d'une page neuve
			$this->assertTrue(str_ends_with($this->update($update, "# Page\n\n## ".$title."\n"), " |\n\n"), $title.' : une section vide reçoit sa table');

		}

	}

	/**
	 * Le sommaire d'endpoints/README.md sur une spécification réduite : chaque ressource mène à sa page et chaque
	 * route à son ancre, telles que GitBook les publie. Les deux ancres sont celles relevées le 2026-11-25 dans la
	 * page des notes, et la même méthode les calcule pour la liste. Une ressource et un groupe s'affichent, comme leur
	 * adresse se forme, par le libellé de leur page et non par le nom de leur tag, l'adresse sans l'apostrophe, et
	 * une ressource sans groupe vient en tête de son domaine. Un résumé qui porte du HTML ou la fin du bloc dépliant
	 * sort échappé, et la page se relit à l'identique.
	 */
	public function testReadmeLinksResourcesAndRoutes(): void {

		$this->assertEquals('get-notelist', ApiDocLib::getRouteAnchor('GET', '/noteList'));
		$this->assertEquals('put-note-id-pinned', ApiDocLib::getRouteAnchor('PUT', '/note/{id}/pinned'));

		$spec = [
			'tags' => [
				['name' => 'Général', 'x-displayName' => 'Général'],
				['name' => 'Notes et carnets', 'x-displayName' => 'Notes et carnets', 'x-parent' => 'Général'],
				['name' => 'Notes', 'x-displayName' => 'Notes', 'x-parent' => 'Notes et carnets', 'x-page-description' => 'Les notes de la structure.'],
				['name' => 'Production', 'x-displayName' => 'Production'],
				['name' => 'Outils de caisse', 'x-displayName' => 'Outils', 'x-parent' => 'Production'],
				['name' => 'Ventes en caisse', 'x-displayName' => 'Ventes', 'x-parent' => 'Outils de caisse', 'x-page-description' => 'Les ventes.'],
				['name' => 'Compteurs d\'eau', 'x-displayName' => 'Compteurs d\'eau', 'x-parent' => 'Production', 'x-page-description' => 'Les compteurs.'],
			],
			'paths' => [
				'/noteList' => ['get' => ['tags' => ['Notes'], 'summary' => 'Lister les notes']],
				'/note/{id}/pinned' => ['put' => ['tags' => ['Notes'], 'summary' => 'Épingler une note']],
				'/note/{id}' => ['delete' => ['tags' => ['Notes'], 'summary' => 'Supprimer une note'], 'get' => ['tags' => ['Notes'], 'summary' => 'Lire une note']],
				'/sale/{id}' => ['get' => ['tags' => ['Ventes en caisse'], 'summary' => 'Lire l\'a | b <script></details> & c']],
				'/waterMeterList' => ['get' => ['tags' => ['Compteurs d\'eau'], 'summary' => 'Lister les compteurs']],
			],
		];

		$notes = ApiDocLib::DOC_URL.'/endpoints/general/notes-et-carnets/notes';
		$sales = ApiDocLib::DOC_URL.'/endpoints/production/outils/ventes';
		$meters = ApiDocLib::DOC_URL.'/endpoints/production/compteurs-deau';

		$expected = "<details>\n\n<summary>Général</summary>\n\n### Notes et carnets\n\n".
			"* [**Notes**](".$notes."). Les notes de la structure.\n".
			"  * [`GET /note/{id}`](".$notes."#get-note-id) Lire une note\n".
			"  * [`DELETE /note/{id}`](".$notes."#delete-note-id) Supprimer une note\n".
			"  * [`PUT /note/{id}/pinned`](".$notes."#".ApiDocLib::getRouteAnchor('PUT', '/note/{id}/pinned').") Épingler une note\n".
			"  * [`GET /noteList`](".$notes."#".ApiDocLib::getRouteAnchor('GET', '/noteList').") Lister les notes\n\n</details>\n\n".
			"<details>\n\n<summary>Production</summary>\n\n".
			"* [**Compteurs d'eau**](".$meters."). Les compteurs.\n".
			"  * [`GET /waterMeterList`](".$meters."#get-watermeterlist) Lister les compteurs\n\n### Outils\n\n".
			"* [**Ventes**](".$sales."). Les ventes.\n".
			"  * [`GET /sale/{id}`](".$sales."#get-sale-id) Lire l'a | b &lt;script&gt;&lt;/details&gt; &amp; c\n\n</details>\n\n";

		$content = $this->getPage('Ressources disponibles', "<details>\n\n<summary>Ancien</summary>\n\n* **Notes**. Ancien.\n\n</details>\n");

		$update = fn(string $path) => ApiDocLib::updateReadme($path, $spec);
		$first = $this->update($update, $content);

		$this->assertEquals("# Page\n\nLa prose qui précède.\n\n## Ressources disponibles\n\n".$expected."## Suite\n\nLa fin de la page.\n", $first);
		$this->assertEquals($first, $this->update($update, $first), 'Une seconde génération rend la même page');

	}

	/**
	 * Une erreur de PCRE arrête la génération et laisse la page rédigée telle quelle : preg_replace_callback()
	 * rend alors NULL, que file_put_contents() écrirait comme une page vide. Le sommaire d'endpoints/README.md,
	 * réécrit de la même façon par updateReadme(), est éprouvé avec les trois tables.
	 *
	 * L'erreur vient d'une ancienne table de 2 000 lignes, que la limite de retours arrière, abaissée le temps
	 * de l'appel, ne laisse pas lire avec JIT comme sans. Une limite assez basse pour une petite page ferait
	 * échouer avant elle les motifs courts que lit la construction de la table (le nom d'une ressource,
	 * framework/core/Api.php), et sans JIT l'exception ne viendrait plus du générateur.
	 */
	public function testPcreErrorLeavesThePageIntact(): void {

		$updates = $this->getBlocks() + [
			'Ressources disponibles' => fn(string $path) => ApiDocLib::updateReadme($path, ['tags' => [], 'paths' => []]),
		];

		$backtrackLimit = ini_get('pcre.backtrack_limit');

		foreach($updates as $title => $update) {

			$content = $this->getPage($title, "| Ancienne | table |\n|---|---|\n".str_repeat("| périmée | ligne |\n", 2000)."\nLa prose qui suit la table.\n");

			$path = tempnam(sys_get_temp_dir(), 'apidoc-');
			file_put_contents($path, $content);

			try {
				ini_set('pcre.backtrack_limit', '1000');
				$update($path);
				$this->assertFail($title.' : une erreur de PCRE doit lever');
			} catch(\Exception $e) {
				$this->assertException($e, 'Page '.$path.' was not rewritten (Backtrack limit exhausted)');
			} finally {
				ini_set('pcre.backtrack_limit', $backtrackLimit);
			}

			$this->assertEquals($content, file_get_contents($path), $title.' : la page reste intacte');

			unlink($path);

			// Sans quoi une page qui ne change jamais, quelle que soit la limite, passerait le cas
			$this->assertDiffer($content, $this->update($update, $content), $title.' : la limite rendue, la page est réécrite');

		}

	}

	/** Le générateur ne crée pas une page rédigée qui manque, et ne touche pas une page sans le titre. */
	public function testMissingPageOrTitleIsLeftAlone(): void {

		foreach($this->getBlocks() as $title => $update) {

			$path = tempnam(sys_get_temp_dir(), 'apidoc-');
			unlink($path);

			$update($path);

			$this->assertFalse(file_exists($path), $title.' : une page absente reste absente');

			$content = "# Page\n\n### ".$title."\n\n| Une | table |\n|---|---|\n\n## ".$title."s\n\nTexte.\n";

			$this->assertEquals($content, $this->update($update, $content), $title.' : une page sans le titre exact reste telle quelle');

		}

	}

}
?>
