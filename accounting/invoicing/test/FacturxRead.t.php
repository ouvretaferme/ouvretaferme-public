<?php
namespace invoicing;

/**
 * Lecture du XML attaché à un Factur-X (FacturxLib::read()), et les bornes de node à la lecture comme à l'écriture
 * (FacturxLib::embed()).
 *
 * L'envoi à la plateforme agréée relit le CII du Factur-X émis, et l'UBL qui part à sa place en reprend
 * les textes tels qu'ils sont écrits (selling\InvoicingLib::getIssued()). Une lecture qui perdrait un
 * blanc ou un caractère accentué ferait partir un nom ou une adresse que la facture émise ne porte pas,
 * sans rien signaler : c'est ce que le premier cas protège.
 *
 * Le PDF de départ est écrit à la main, sans base ni Chrome : les deux scripts node ne demandent
 * qu'un PDF que pdf-lib sait ouvrir.
 *
 * Lancement : dev/test package=invoicing file=FacturxRead
 */
class FacturxReadTest extends \Test {

	private const XML = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rsm:CrossIndustryInvoice>\n\t<ram:Name>Épicerie   de l'Allier</ram:Name>  \n</rsm:CrossIndustryInvoice>\n";

	/**
	 * La sonde que `FacturxLib::runNode()` lance à la place de facturxRead.js : les variables d'environnement qu'elle reçoit,
	 * et la cible de chacun de ses descripteurs au-delà de 2. Elle n'imprime que des noms de variables et des cibles.
	 */
	private const PROBE = <<<'JS'
		const fs = require('fs');

		const descriptors = fs.readdirSync('/proc/self/fd').filter(descriptor => Number(descriptor) > 2).map(descriptor => {
			try {
				return fs.readlinkSync('/proc/self/fd/' + descriptor);
			} catch(e) {
				return '';
			}
		});

		process.stdout.write(JSON.stringify({environment: Object.keys(process.env), descriptors}));
		JS;

	// Publique : InvoiceSend y embarque le CII d'une facture, sans Chrome
	public static function getPdf(): string {

		$objects = [
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>',
		];

		$pdf = "%PDF-1.7\n";
		$offsets = [];

		foreach($objects as $index => $object) {
			$offsets[] = strlen($pdf);
			$pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
		}

		$xref = strlen($pdf);

		$pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

		foreach($offsets as $offset) {
			$pdf .= sprintf('%010d', $offset)." 00000 n \n";
		}

		$pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";

		return $pdf;

	}

	public function testTheAttachedXmlIsReadBackUnchanged(): void {

		$facturx = FacturxLib::embed(self::getPdf(), self::XML, 'FA1', 'Structure de test');

		$this->assertEquals(self::XML, FacturxLib::read($facturx), 'le XML relu est celui qui a été attaché, blancs et accents compris');

	}

	// Les métadonnées XMP portent le nom du vendeur : écrites hors UTF-8, un accent rendait le Factur-X
	// illisible à la plateforme agréée (selling\Invoice #39318, le 30/10/2026)
	public function testTheMetadataIsWrittenInUtf8(): void {

		$facturx = FacturxLib::embed(self::getPdf(), self::XML, 'FA1', 'Épicerie de Noël');

		preg_match('/<\?xpacket begin=.*?<\?xpacket end="w"\?>/s', $facturx, $matches);

		$this->assertTrue(mb_check_encoding($matches[0], 'UTF-8'), 'le XMP est en UTF-8');
		$this->assertTrue(str_contains($matches[0], 'Épicerie de Noël'), 'le nom du vendeur garde ses accents');

	}

	// Le titre et l'auteur, chacun à sa place, passent la ligne de commande sans que le shell y touche
	public function testTheTitleAndTheAuthorAreThoseOfTheInvoice(): void {

		$facturx = FacturxLib::embed(self::getPdf(), self::XML, 'FA "1" $(id)', "L'Épicerie; & Cie");

		preg_match('/<dc:title>.*?<rdf:li[^>]*>(.*?)<\/rdf:li>/s', $facturx, $title);
		preg_match('/<dc:creator>.*?<rdf:li[^>]*>(.*?)<\/rdf:li>/s', $facturx, $author);

		$this->assertEquals('FA "1" $(id)', html_entity_decode($title[1] ?? ''), 'le titre est le numéro de la facture');
		$this->assertEquals("L'Épicerie; & Cie", html_entity_decode($author[1] ?? ''), 'l\'auteur est le vendeur');

	}

	// Le message cite ce que node a écrit, seule trace de la cause quand la facture garde son PDF simple
	public function testAFailedEmbedSaysWhy(): void {

		try {
			FacturxLib::embed('pas un PDF', self::XML, 'FA1', 'Structure de test');
			$this->assertTrue(FALSE, 'un PDF illisible doit lever');
		} catch(\Exception $e) {
			$this->assertTrue(str_starts_with($e->getMessage(), 'Factur-X not generated, facturx.js exited with 1: '), 'l\'échec et le code de node ('.$e->getMessage().')');
			$this->assertTrue(str_contains($e->getMessage(), 'No PDF header found'), 'et la raison que node a donnée ('.$e->getMessage().')');
		}

	}

	public function testAPlainPdfHasNoXml(): void {

		$this->assertEquals(NULL, FacturxLib::read(self::getPdf()), 'un PDF simple ne porte pas de factur-x.xml');

	}

	public function testAnUnreadableFileRaisesAnError(): void {

		try {
			FacturxLib::read('pas un PDF');
			$this->assertTrue(FALSE, 'un fichier illisible doit lever une exception, pas passer pour un PDF simple');
		} catch(\Exception $e) {
			$this->assertTrue(str_contains($e->getMessage(), 'Factur-X not read'), 'le message nomme la lecture du Factur-X');
		}

	}

	/**
	 * Un plafond de mémoire que node ne tient pas rend l'exception d'un PDF illisible, sur un Factur-X que le plafond
	 * ordinaire laisse lire : un plafond absent de la commande laisserait passer la lecture.
	 */
	public function testAMemoryBoundTooLowFailsLikeAnUnreadableFile(): void {

		$facturx = FacturxLib::embed(self::getPdf(), self::XML, 'FA1', 'Structure de test');

		$this->assertEquals(self::XML, FacturxLib::read($facturx), 'précondition : le Factur-X se lit sous le plafond ordinaire');

		try {
			FacturxLib::read($facturx, memory: 1024);
			$this->assertTrue(FALSE, 'une lecture sous 1 Mio d\'adressage doit échouer, le plafond n\'est pas posé sur node');
		} catch(\Exception $e) {
			$this->assertTrue(str_contains($e->getMessage(), 'Factur-X not read'), 'l\'échec est celui d\'un PDF illisible');
		}

	}

	/**
	 * Une lecture sans délai donné est bornée par `FacturxLib::TIMEOUT` : la file lit les PDF déposés sans en
	 * passer, et un PDF qui ferait tourner node sans fin y retiendrait le processus de toutes les structures.
	 * Attendre le délai par défaut coûterait `FacturxLib::TIMEOUT` secondes au test : il prouve que c'est lui
	 * que `read()` prend, puis qu'un délai dépassé arrête node et lève, au lieu d'attendre la fin de la lecture.
	 */
	public function testAReadIsAlwaysBounded(): void {

		$timeout = new \ReflectionMethod(FacturxLib::class, 'read')->getParameters()[1];

		$this->assertTrue($timeout->allowsNull() === FALSE, 'aucun appelant ne peut lire sans délai');
		$this->assertEquals('self::TIMEOUT', $timeout->getDefaultValueConstantName(), 'sans délai donné, la lecture prend celui de FacturxLib');

		$facturx = FacturxLib::embed(self::getPdf(), self::XML, 'FA1', 'Structure de test');

		$started = hrtime(TRUE);

		try {
			FacturxLib::read($facturx, 0.01);
			$this->assertTrue(FALSE, 'une lecture qui dépasse son délai doit lever');
		} catch(\Exception $e) {
			$this->assertTrue(str_contains($e->getMessage(), 'exited with 124'), 'node arrêté par timeout ('.$e->getMessage().')');
		}

		$milliseconds = (hrtime(TRUE) - $started) / 1000000;

		$this->assertTrue($milliseconds < 1000, 'node arrêté au délai, et non au bout de sa lecture ('.round($milliseconds).' ms)');

	}

	/**
	 * L'écriture d'un Factur-X prend les bornes de la lecture : sans elles, un PDF sur lequel pdf-lib tourne sans fin
	 * retiendrait la génération de la facture. L'appelant garde alors le PDF simple.
	 */
	public function testAnEmbedIsAlwaysBounded(): void {

		$parameters = [];

		foreach(new \ReflectionMethod(FacturxLib::class, 'embed')->getParameters() as $parameter) {
			$parameters[$parameter->getName()] = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValueConstantName() : NULL;
		}

		$this->assertEquals(['self::TIMEOUT', 'self::MEMORY'], [$parameters['timeout'] ?? NULL, $parameters['memory'] ?? NULL], 'sans borne donnée, l\'écriture prend celles de FacturxLib');

		$this->assertEquals(self::XML, FacturxLib::read(FacturxLib::embed(self::getPdf(), self::XML, 'FA1', 'Structure de test')), 'précondition : le Factur-X s\'écrit sous les bornes ordinaires');

		foreach([
			'exited with 124' => ['timeout' => 0.01],
			'Factur-X not generated' => ['memory' => 1024],
		] as $message => $bound) {

			try {
				FacturxLib::embed(self::getPdf(), self::XML, 'FA1', 'Structure de test', ...$bound);
				$this->assertTrue(FALSE, key($bound).' : l\'écriture qui dépasse sa borne doit lever');
			} catch(\Exception $e) {
				$this->assertTrue(str_contains($e->getMessage(), $message), key($bound).' : node arrêté par sa borne ('.$e->getMessage().')');
			}

		}

	}

	/**
	 * node lancé sur un PDF déposé ne reçoit de PHP ni son environnement, PATH excepté, ni ses descripteurs au-delà de 2 :
	 * ni les connexions à la base et à Redis du processus de la file, ni un fichier qu'il a ouvert. La sonde est lancée
	 * par `FacturxLib::runNode()`, comme facturxRead.js par `read()`. Le témoin la lance par `Test::evalNode()`, qui ne
	 * ferme aucun descripteur et passe PATH : sans ce qu'il voit, une sonde cassée rendrait le test vert.
	 */
	public function testNodeInheritsNothingFromPhp(): void {

		$probe = sys_get_temp_dir().'/facturx-probe-'.bin2hex(random_bytes(8)).'.js';
		$output = $probe.'.txt';
		$marker = tmpfile();

		file_put_contents($probe, self::PROBE);
		putenv('FACTURX_PROBE=php');

		// Une requête et une lecture ouvrent les connexions de ce processus à la base et à Redis
		\user\User::model()->select('id')->get();
		\Cache::redis()->get('facturx-probe');

		try {

			$markerPath = stream_get_meta_data($marker)['uri'];

			$witness = $this->evalNode(self::PROBE);

			$this->assertTrue(in_array($markerPath, $witness['descriptors'] ?? []), 'témoin : la sonde lancée sans précaution voit le fichier ouvert par PHP');
			$this->assertTrue(count(array_filter($witness['descriptors'] ?? [], fn(string $target) => str_starts_with($target, 'socket:'))) > 0, 'témoin : la sonde lancée sans précaution voit les connexions de PHP');
			$this->assertEquals(['PATH'], $witness['environment'] ?? NULL, 'témoin : la sonde lit son environnement');

			$code = new \ReflectionMethod(FacturxLib::class, 'runNode')->invoke(NULL, $probe, [], $output, FacturxLib::TIMEOUT, FacturxLib::MEMORY);
			$seen = json_decode((string)file_get_contents($output), TRUE);

			$this->assertEquals(0, $code, 'la sonde tourne jusqu\'au bout ('.file_get_contents($output).')');
			$this->assertTrue(getenv('FACTURX_PROBE') === 'php', 'précondition : PHP porte une variable que node ne doit pas voir');
			$this->assertEquals(['PATH'], $seen['environment'] ?? NULL, 'node ne reçoit que PATH de l\'environnement de PHP');
			$this->assertFalse(in_array($markerPath, $seen['descriptors'] ?? [$markerPath]), 'node ne reçoit pas un fichier ouvert par PHP');
			$this->assertEquals([], array_values(array_filter($seen['descriptors'] ?? ['socket:'], fn(string $target) => str_starts_with($target, 'socket:'))), 'node ne reçoit aucune connexion de PHP');

		} finally {

			putenv('FACTURX_PROBE');
			fclose($marker);

			foreach([$probe, $output] as $file) {
				if(is_file($file)) {
					unlink($file);
				}
			}

		}

	}

	/**
	 * php-fpm peut tourner sans PATH : la lecture passe encore, sur le PATH que `FacturxLib::runNode()` prend alors.
	 */
	public function testAReadWithoutPathStillRuns(): void {

		$path = getenv('PATH');
		putenv('PATH');

		try {
			$this->assertEquals(NULL, FacturxLib::read(self::getPdf()), 'un PDF simple se lit sans PATH dans l\'environnement de PHP');
		} finally {
			putenv('PATH='.$path);
		}

	}

	/**
	 * Le plafond laisse au moins la moitié en plus de ce qu'il faut pour lire le cas le plus lourd : un Factur-X de
	 * la taille d'un dépôt, dont le XML de 20 Mo, attaché en FlateDecode, se décode en mémoire, se lit encore sous
	 * les deux tiers de `FacturxLib::MEMORY`, et sous la moitié de `FacturxLib::TIMEOUT`. Pas sous la moitié du
	 * plafond : ce que node demande dépend de la machine, et la dépasse sur certaines. Le cas d'un vrai formulaire
	 * est dans FacturxCerfa.
	 */
	public function testMemoryLeavesMargin(): void {

		// Des octets aléatoires, que la compression ne réduit pas : le PDF garde la taille d'un dépôt
		$xml = base64_encode(random_bytes(15 * 1024 * 1024));
		$facturx = FacturxLib::embed(self::getPdf(), $xml, 'FA1', 'Structure de test');

		$this->assertTrue(FacturxLib::read($facturx, FacturxLib::TIMEOUT / 2, intdiv(FacturxLib::MEMORY * 2, 3)) === $xml, 'le Factur-X au XML de 20 Mo se lit sous les deux tiers du plafond et la moitié du délai');

		// Sous le seuil, des lectures passent encore dans une bande étroite (`FacturxLib::MEMORY`), où les deux tiers
		// d'un plafond trop bas peuvent tomber : ses trois quarts sont alors au-dessus de la bande, où tout échoue
		$this->assertTrue(FacturxLib::read($facturx, FacturxLib::TIMEOUT / 2, intdiv(FacturxLib::MEMORY * 3, 4)) === $xml, 'le Factur-X au XML de 20 Mo se lit sous les trois quarts du plafond et la moitié du délai');

	}

}
?>
