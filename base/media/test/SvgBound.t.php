<?php
namespace media;

/**
 * Le rendu d'un SVG déposé (`SvgLib::rasterize()`) tient dans ses bornes : un SVG ordinaire se rend, un SVG
 * qui demanderait un calcul sans fin est refusé avant que l'upload n'attende.
 *
 * Aucune écriture en base ; les fichiers vivent dans le répertoire temporaire et s'effacent.
 *
 * Lancement : dev/test package=media file=SvgBound
 */
class SvgBoundTest extends \Test {

	public function testOrdinary(): void {

		$png = $this->rasterize('<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300"><rect width="400" height="300" fill="#4a7"/><circle cx="200" cy="150" r="90" fill="#fc3"/></svg>');

		try {

			$this->assertTrue($png !== NULL, 'le SVG ordinaire se rend');
			$this->assertEquals([SvgLib::MAX_RASTER, 1500], array_slice(getimagesize($png), 0, 2), 'en PNG au plafond du rendu');

		} finally {
			if($png !== NULL) {
				unlink($png);
			}
		}

	}

	/**
	 * Trente groupes imbriqués, chacun sous soixante flous : 3 Ko de SVG, et plus de quarante secondes de calcul
	 * sans borne (mesuré le 2026-12-18).
	 */
	public function testNestedFilters(): void {

		$blurs = str_repeat('<feGaussianBlur stdDeviation="40"/>', 60);

		$start = hrtime(TRUE);
		$png = $this->rasterize('<svg xmlns="http://www.w3.org/2000/svg" width="2000" height="2000"><filter id="f" x="-1" y="-1" width="3" height="3">'.$blurs.'</filter>'.str_repeat('<g filter="url(#f)">', 30).'<rect width="1000" height="1000" fill="#4a7"/>'.str_repeat('</g>', 30).'</svg>');

		$this->assertEquals(NULL, $png, 'le SVG est refusé');
		$this->assertTrue(hrtime(TRUE) - $start < (SvgLib::TIMEOUT + 5) * 1000000000, 'avant que l\'upload n\'attende plus que la borne');

	}

	private function rasterize(string $svg): ?string {

		$file = tempnam(sys_get_temp_dir(), 'svg-test-');

		try {
			file_put_contents($file, $svg);
			return SvgLib::rasterize($file, SvgLib::MAX_RASTER);
		} finally {
			unlink($file);
		}

	}

}
?>
