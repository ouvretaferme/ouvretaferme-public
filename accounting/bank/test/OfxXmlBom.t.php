<?php
namespace bank;

/**
 * Un relevé OFX 2, en XML, se lit comme un OFX 1, qu'il commence par sa déclaration XML ou par le BOM d'un export
 * (`OfxParserLib::extractFile()`). Précédé d'un BOM, il prenait une autre lecture qui gardait ses balises en majuscules :
 * aucune date n'était trouvée et l'import était refusé.
 *
 * Aucune écriture en base, un fichier temporaire par lecture.
 *
 * Lancement : dev/test package=bank file=OfxXmlBom
 */
class OfxXmlBomTest extends \Test {

	const OFX = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<?OFX OFXHEADER="200" VERSION="220"?>'."\n".'<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKTRANLIST><DTSTART>20260301</DTSTART><DTEND>20260331</DTEND><STMTTRN><TRNTYPE>DEBIT</TRNTYPE><DTPOSTED>20260310</DTPOSTED><TRNAMT>-12.50</TRNAMT><FITID>A1</FITID><NAME>Achat du décor</NAME></STMTTRN></BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>';

	public function testXmlWithAndWithoutBomReadTheSameDates(): void {

		foreach(['sans BOM' => '', 'avec BOM' => "\xEF\xBB\xBF"] as $label => $prefix) {

			$filepath = tempnam(sys_get_temp_dir(), 'ofx');
			file_put_contents($filepath, $prefix.self::OFX);

			try {

				$fw = new \FailWatch();
				$import = OfxParserLib::extractImport(OfxParserLib::extractFile($filepath));

				$this->assertEquals([], $fw->get(), 'le relevé '.$label.' a des dates lisibles');
				$this->assertEquals(['2026-03-01', '2026-03-31'], [substr($import['startDate'] ?? '', 0, 10), substr($import['endDate'] ?? '', 0, 10)], 'le relevé '.$label.' rend sa période');

			} finally {
				unlink($filepath);
			}

		}

	}

}
?>
