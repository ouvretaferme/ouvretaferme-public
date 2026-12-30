<?php
namespace main;

/**
 * La lecture d'un fichier téléversé par `main\CsvLib::upload()`, que reprennent tous les imports CSV
 * hors FEC (tiers, produits, clients, prix, cultures, pluviomètre, immobilisations).
 *
 * Le fichier se pose par `\Upload::simulate()`, comme le ferait le formulaire, et le rappel rend les
 * lignes lues, que l'import range dans Redis sous une clé propre à ce test.
 *
 * Lancement : dev/test package=main file=CsvUpload
 */
class CsvUploadTest extends \Test {

	private const KEY = 'test-csv-upload';

	public function tearDown(): void {

		\Cache::redis()->delete(self::KEY);
		unset($_FILES['csv']);

	}

	private function upload(string $content): array {

		\Upload::simulate('csv', $content, 'test.csv');

		$lines = [];

		$this->assertTrue(CsvLib::upload(self::KEY, function(array $csv) use(&$lines) {
			$lines = $csv;
			return $csv;
		}));

		return $lines;

	}

	/**
	 * Un export d'Excel en Windows-1252 presque tout en ASCII est pris pour de l'UTF-8 par
	 * mb_detect_encoding() : l'apostrophe (0x92) et l'euro (0x80) restaient des octets invalides.
	 */
	public function testWindows1252MostlyAsciiIsConverted(): void {

		$content = str_repeat("Carotte;Legume;1,50\n", 50)."Client l\x92AMAP;5 \x80;caf\xE9";

		$lines = $this->upload($content);

		$this->assertEquals(['Client l’AMAP', '5 €', 'café'], end($lines));

	}

	/**
	 * Le même fichier avec des accents passe pour de l'ISO-8859-1, où 0x92 et 0x80 sont des
	 * caractères de contrôle et non l'apostrophe et l'euro d'Excel.
	 */
	public function testWindows1252WithAccentsIsConverted(): void {

		$content = str_repeat("Carotte;L\xE9gume;1,50\n", 50)."Client l\x92AMAP;5 \x80;caf\xE9";

		$lines = $this->upload($content);

		$this->assertEquals(['Carotte', 'Légume', '1,50'], $lines[0]);
		$this->assertEquals(['Client l’AMAP', '5 €', 'café'], end($lines));

	}

	/**
	 * Un fichier en UTF-8 dont un caractère a été coupé garde ses accents et perd l'octet orphelin,
	 * au lieu d'être relu en entier comme du Windows-1252.
	 */
	public function testUtf8WithOrphanByteKeepsItsAccents(): void {

		$content = str_repeat("Carotte;Légume;1,50 €\n", 50)."Client l’AMAP;caf\xC3;5 €";

		$lines = $this->upload($content);

		$this->assertEquals(['Carotte', 'Légume', '1,50 €'], $lines[0]);
		$this->assertEquals(['Client l’AMAP', 'caf', '5 €'], end($lines));

	}

	public function testUtf8IsUntouched(): void {

		$lines = $this->upload("\xEF\xBB\xBFClient l’AMAP;5 €;café");

		$this->assertEquals([['Client l’AMAP', '5 €', 'café']], $lines);

	}

	public function testUtf16IsConverted(): void {

		$lines = $this->upload("\xFF\xFE".mb_convert_encoding("Client l’AMAP;5 €;café", 'UTF-16LE', 'UTF-8'));

		$this->assertEquals([['Client l’AMAP', '5 €', 'café']], $lines);

	}

	/** Un tableur écrit les lignes vides qu'il garde sous les données, par des séparateurs seuls ou par rien. */
	public function testEmptyRowsAreDropped(): void {

		$lines = $this->upload("name;price\r\nCarotte;2\r\n\r\n;\r\nRadis;3\r\n ; \r\n");

		$this->assertEquals([['name', 'price'], ['Carotte', '2'], ['Radis', '3']], $lines);

	}

	/** Une tabulation en tête est une première colonne sans titre, et non un blanc à retirer. */
	public function testUntitledFirstColumnKeepsItsPlace(): void {

		$lines = $this->upload("\tname\tprice\n1\tCarotte\t2");

		$this->assertEquals([['', 'name', 'price'], ['1', 'Carotte', '2']], $lines);

	}

	/**
	 * Le « CSV (Macintosh) » d'Excel finit ses lignes par un retour chariot seul : le séparateur se lit sur la
	 * première ligne, et non sur les virgules de tout le fichier.
	 */
	public function testMacintoshRowsKeepTheirDelimiter(): void {

		$lines = $this->upload("name;price\rCarotte, botte, fanes;2,50\rRadis, rose;3,10");

		$this->assertEquals([['name', 'price'], ['Carotte, botte, fanes', '2,50'], ['Radis, rose', '3,10']], $lines);

	}

	public function testInterruptedUploadIsReported(): void {

		$_FILES['csv'] = ['name' => 'test.csv', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 0];

		$fw = new \FailWatch();

		$this->assertFalse(CsvLib::upload(self::KEY, fn(array $csv): array => $csv));
		$this->assertTrue($fw->has('csvUpload'), 'l\'envoi coupé se dit : '.json_encode($fw->get()));

	}

}
