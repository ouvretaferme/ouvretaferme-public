<?php
namespace trial;

/**
 * Les photos d'une case : le plafond, le fichier qui doit appartenir à qui le pose et ne servir qu'une
 * fois, le critère qui les accepte, et le média qui part avec la photo.
 *
 * Lancement : dev/test package=trial file=Photo
 */
class PhotoTest extends SaisieDecorTest {

	public function testCreate(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::PHOTO, 'name' => 'Aspect'], []],
		]);

		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getCriterion($eTrial, 'Aspect');

		for($photo = 1; $photo <= Photo::MAX; $photo++) {
			$this->assertTrue($this->createPhoto($eParticipant, $eVariety, $eCriterion, $this->createMedia())->ok(), 'photo '.$photo.' posée');
		}

		$this->assertTrue($this->createPhoto($eParticipant, $eVariety, $eCriterion, $this->createMedia())->has('Photo::hash.max'), 'une photo de plus que le plafond est refusée');

		$cPhoto = PhotoLib::getByParticipant($eParticipant)[$eVariety['id']][$eCriterion['id']];
		$hashUsed = $cPhoto->first()['hash'];

		$this->assertTrue($this->createPhoto($eParticipant, $this->getVariety($eTrial, 'Variété B'), $eCriterion, $hashUsed)->has('Photo::hash.used'), 'un fichier déjà porté par une photo est refusé');

		$this->assertTrue($this->createPhoto($eParticipant, $this->getVariety($eTrial, 'Variété B'), $this->getOverall($eTrial), $this->createMedia())->has('Photo::criterion.photos'), 'un critère sans photos les refuse');

		$this->setUser($this->eUserStaff);
		$hashStaff = $this->createMedia();
		$this->setUser($this->eUserMember);
		$this->assertTrue($this->createPhoto($eParticipant, $this->getVariety($eTrial, 'Variété B'), $eCriterion, $hashStaff)->has('Photo::hash.owner'), 'le fichier d\'un autre compte est refusé');

		ParticipantVarietyLib::updateNotGrown($eParticipant, $this->getVariety($eTrial, 'Variété B'), TRUE, FALSE);
		$this->assertTrue($this->createPhoto($eParticipant, $this->getVariety($eTrial, 'Variété B'), $eCriterion, $this->createMedia())->has('Photo::variety.notGrown'), 'une variété non cultivée ne reçoit pas de photo');

	}

	/**
	 * L'avancement compte une variété dès sa première photo, comme la carte de la saisie
	 * (`ParticipantLib::prepareEntry()`), et une variété qui porte une photo et une note ne compte qu'une fois.
	 */
	public function testProgress(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::PHOTO, 'name' => 'Aspect'], []],
		]);

		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$eVarietyA = $this->getVariety($eTrial, 'Variété A');
		$eVarietyB = $this->getVariety($eTrial, 'Variété B');
		$eCriterion = $this->getCriterion($eTrial, 'Aspect');

		$progress = fn() => ParticipantLib::getByTrial($eTrial)[$eParticipant['id']]['varietiesFilled'];

		$this->assertEquals(0, $progress(), 'rien de saisi');

		$this->assertTrue($this->createPhoto($eParticipant, $eVarietyA, $eCriterion, $this->createMedia())->ok());
		$this->assertTrue($this->createPhoto($eParticipant, $eVarietyA, $eCriterion, $this->createMedia())->ok());
		$this->assertEquals(1, $progress(), 'deux photos d\'une variété la comptent une fois');

		$this->assertTrue($this->createPhoto($eParticipant, $eVarietyB, $eCriterion, $this->createMedia())->ok());
		$this->assertEquals(2, $progress(), 'des photos seules comptent leurs variétés');

		$eCriterionOverall = $this->getOverall($eTrial);
		$this->assertTrue($this->save($eParticipant, $eVarietyA, new \Collection([$eCriterionOverall['id'] => $eCriterionOverall]), ['rating' => [Value::getIndex($eVarietyA, $eCriterionOverall) => 4]])->ok());
		$this->assertEquals(2, $progress(), 'une photo et une note sur la même variété ne la comptent qu\'une fois');

	}

	/**
	 * La route `/trial/photo/{hash}` elle-même, jouée comme le navigateur l'ouvre : le participant reçoit le fichier,
	 * l'original et un format déclaré, et une taille que `trial-photo` ne déclare pas rend la même 404 qu'une photo
	 * inconnue. Forme reprise de `forum\PhotoPrivateTest` (`PhotoFixtureTest::runGet()`).
	 */
	public function testRoute(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::PHOTO, 'name' => 'Aspect'], []],
		]);

		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$hash = $this->createMedia();

		$this->assertTrue($this->createPhoto($eParticipant, $this->getVariety($eTrial, 'Variété A'), $this->getCriterion($eTrial, 'Aspect'), $hash)->ok(), 'la photo est posée');

		// Les fichiers que l'envoi aurait écrits : la transaction du test ne les retire pas, le `finally` le fait.
		$files = [];

		try {

			foreach([NULL, 'm'] as $size) {

				$file = \storage\DriverLib::directory().'/'.new PhotoFileUi()->getBasenameByHash($hash, $size);

				if(is_dir(dirname($file)) === FALSE) {
					mkdir(dirname($file), 0777, TRUE);
				}

				$image = new \Imagick();
				$image->newImage(30, 20, 'white');
				$image->setImageFormat('png');
				$image->writeImage($file);

				$files[$size ?? 'original'] = $file;

			}

			$result = $this->runGet('trial/photo/'.$hash);
			$this->assertTrue($result instanceof \DataAction, 'le participant lit l\'original, lu : '.get_class($result));
			$this->assertEquals(file_get_contents($files['original']), $result instanceof \DataAction ? $result->get() : NULL, 'il reçoit le fichier de la photo');

			$this->assertTrue($this->runGet('trial/photo/'.$hash.'?size=m') instanceof \DataAction, 'il lit le format m');
			$this->assertTrue($this->runGet('trial/photo/'.$hash.'?size=xl') instanceof \NotExistsAction, 'une taille inconnue rend 404');

			$this->setUser(new \user\User());
			$this->assertTrue($this->runGet('trial/photo/'.$hash) instanceof \NotExistsAction, 'sans session, 404');

		} finally {
			array_map(unlink(...), $files);
		}

	}

	/** La vraie page en GET, ce qu'elle lève. Forme de `forum\PhotoFixtureTest::runGet()`. */
	private function runGet(string $path): \Throwable {

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'GET');

		[$path, $query] = explode('?', $path, 2) + [1 => ''];
		parse_str($query, $_GET);
		$_REQUEST = $_GET;

		try {
			\Page::execute(\Route::getCompatiblePages($path), new \stdClass());
		} catch(\Throwable $e) {
			return $e;
		} finally {
			$_GET = [];
			$_REQUEST = [];
			$method->setValue(NULL, $methodBefore);
		}

		return new \LogicException('l\'adresse '.$path.' n\'a rien levé');

	}

	public function testDelete(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::PHOTO, 'name' => 'Aspect'], []],
		]);

		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getCriterion($eTrial, 'Aspect');

		$hash = $this->createMedia();
		$hashOrphan = $this->createMedia();

		$this->createPhoto($eParticipant, $eVariety, $eCriterion, $hash);

		$ePhoto = PhotoLib::getByParticipant($eParticipant)[$eVariety['id']][$eCriterion['id']]->first();
		PhotoLib::delete($ePhoto);

		$this->assertEquals(\media\Media::DELETED, \media\Media::model()->select('status')->whereType('trial-photo')->whereHash($hash)->get()['status'], 'le média d\'une photo retirée est effacé');

		// La passe de nettoyage part d'un média en attente : `CleanLib` met les médias en SEARCHING
		// avant d'appeler la surcharge, qui ne remet ACTIVE que ce qu'une photo porte.
		\media\Media::model()->whereType('trial-photo')->whereHash($hashOrphan)->update(['status' => \media\Media::SEARCHING]);
		new PhotoFileLib()->clean();
		$this->assertEquals(\media\Media::SEARCHING, \media\Media::model()->select('status')->whereType('trial-photo')->whereHash($hashOrphan)->get()['status'], 'un fichier que nulle photo ne porte n\'est pas retenu');

	}

	public function testReadFile(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::PHOTO, 'name' => 'Aspect'], []],
		]);

		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$hash = $this->createMedia();

		$canRead = function(\user\User $eUser) use ($hash): bool {
			$this->setUser($eUser);
			return PhotoLib::canReadFile(PhotoLib::getMedia($hash));
		};

		$this->assertTrue($canRead($this->eUserMember), 'avant la photo, qui a déposé le fichier le lit, pour l\'aperçu du panneau');
		$this->assertFalse($canRead($this->eUserStaff), 'avant la photo, personne d\'autre');
		$this->assertFalse($canRead(new \user\User()), 'ni une visite sans compte');

		$this->setUser($this->eUserMember);
		$this->assertTrue($this->createPhoto($eParticipant, $this->getVariety($eTrial, 'Variété A'), $this->getCriterion($eTrial, 'Aspect'), $hash)->ok(), 'la photo est posée');

		$this->assertTrue($canRead($this->eUserMember), 'le participant lit sa photo');
		$this->assertTrue($canRead($this->eUserStaff), 'l\'équipe du groupe la lit');
		$this->assertFalse($canRead($this->eUserOther), 'l\'équipe d\'un autre groupe ne la lit pas');
		$this->assertFalse($canRead($this->eUserOutside), 'un compte hors du groupe non plus');
		$this->assertFalse($canRead(new \user\User()), 'ni une visite sans compte');

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);
		$this->assertFalse($canRead($this->eUserStaff), 'un groupe qui éteint les essais ne sert plus ses photos');
		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', TRUE);

		$this->setUser($this->eUserMember);
		PhotoLib::delete(PhotoLib::getByParticipant($eParticipant)->first()->first()->first());
		$this->assertTrue(PhotoLib::getMedia($hash)->empty(), 'une photo retirée ne se sert plus, même à qui l\'a prise');

	}

}
?>
