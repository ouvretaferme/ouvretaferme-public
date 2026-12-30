<?php
namespace financialYear;

require_once __DIR__.'/../../invoicing/test/UploadedFileFixture.php';

/**
 * `FileLib::readUpload()` n'admet qu'un fichier arrivé par un envoi, ce qu'un test ne fait pas. Appelée sans `\`, la
 * fonction de PHP se cherche d'abord dans le paquet : celle-ci admet en plus les fichiers qu'un cas déclare par
 * `\invoicing\UploadedFileFixture::admit()`, qui tient la liste pour les deux paquets.
 *
 * Hors d'un `.t.php`, où l'autoloader interdit une fonction libre : un cas charge ce fichier par `require_once`.
 */
function is_uploaded_file(string $filename): bool {
	return (\is_uploaded_file($filename) or \invoicing\UploadedFileFixture::isAdmitted($filename));
}
?>
