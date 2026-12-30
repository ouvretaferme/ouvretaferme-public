<?php
namespace bank;

/**
 * Un import OFX interrompu par une erreur ne laisse rien : ses opérations restaient dans la liste sous un import en
 * erreur, que l'écran des imports ne montre pas et qui ne pouvait donc pas être supprimé. L'erreur vient ici de
 * la dernière écriture de l'import, une fois ses opérations insérées.
 *
 * Lancement : dev/test package=bank file=OfxImportInterrupted
 */
class OfxImportInterruptedTest extends BankFixtureTest {

	/** Ce que l'import avait inséré quand l'erreur est survenue. */
	public static int $nCashflowInserted = 0;

	private function import(string $filename): Import {

		$day = date('Ymd', strtotime(\Clock::date().' -10 days'));
		$getMovement = fn(string $name, string $amount) => '<STMTTRN><TRNTYPE>CREDIT<DTPOSTED>'.$day.'<TRNAMT>'.$amount.'<FITID>'.$filename.'-'.$name.'<NAME>'.$name.'</STMTTRN>'."\n";

		$filepath = tempnam(sys_get_temp_dir(), 'ofx');

		file_put_contents($filepath, str_replace('<', "\n<", '<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKTRANLIST><DTSTART>'.$day.'<DTEND>'.$day.$getMovement('premier', '12.50').$getMovement('second', '8.00').'</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>'));

		$model = new \ReflectionProperty(ImportElement::class, 'model');
		$modelInitial = Import::model();

		$model->setValue(NULL, new class() extends ImportModel {

			public function update(...$arguments): int {
				OfxImportInterruptedTest::$nCashflowInserted = Cashflow::model()->whereImport($arguments[0])->count();
				throw new \Exception('Écriture du décor interrompue');
			}

		});

		try {
			return ImportLib::importFile($this->eStructure, $this->getBankAccount(), $filepath, $filename);
		} finally {
			$model->setValue(NULL, $modelInitial);
			unlink($filepath);
		}

	}

	public function testNothingIsLeft(): void {

		$filename = 'decor-interrompu-'.uniqid().'.ofx';

		$fw = new \FailWatch();

		// L'erreur est journalisée par trigger_error() : le gestionnaire du test la capte, pour prouver sa cause
		$errors = [];
		set_error_handler(function(int $code, string $message) use(&$errors): bool {
			$errors[] = $message;
			return TRUE;
		});

		try {
			$eImport = $this->import($filename);
		} finally {
			restore_error_handler();
		}

		$this->assertEquals(2, self::$nCashflowInserted, 'l\'erreur survient une fois les opérations insérées');
		$this->assertTrue($fw->has('Import::ofxError'), 'l\'échec est annoncé, lu : '.json_encode($fw->get()));
		$this->assertTrue($errors !== [] and str_contains($errors[0], 'OFX import failed'), 'et journalisé, lu : '.json_encode($errors));
		$this->assertTrue($eImport->empty(), 'aucun import n\'est rendu');
		$this->assertFalse(Import::model()->inTransaction(), 'aucune transaction ne reste ouverte');
		$this->assertEquals(0, Import::model()->whereFilename($filename)->count(), 'aucun import en base');
		$this->assertEquals(0, Cashflow::model()->whereFitid('LIKE', $filename.'%')->count(), 'aucune opération non plus');

	}

	/** L'annulation emporte la transaction d'un appelant, qui le sait par l'exception et ne continue pas sans elle. */
	public function testCallerIsStopped(): void {

		Import::model()->beginTransaction();

		$thrown = FALSE;

		try {
			$this->import('decor-interrompu-'.uniqid().'.ofx');
		} catch(\Throwable) {
			$thrown = TRUE;
		}

		$this->assertTrue($thrown, 'l\'appelant reçoit l\'exception');
		$this->assertFalse(Import::model()->inTransaction(), 'sa transaction est défaite');

	}

}
?>
