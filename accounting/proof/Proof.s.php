<?php
namespace proof;

class ProofSetting extends \Settings {

	/**
	 * Les justificatifs sont ouverts à toutes les structures comptables (décidé le 2026-11-16), et leurs
	 * écrans gardent le cachet de la bêta. La constante a deux lecteurs. `isActive()`, par
	 * `Structure::acceptProof()` : `canProof()` garde par lui le menu, les entrées des opérations bancaires
	 * et de caisse et toutes les pages du package, et la règle de l'écriture sans pièce ni justificatif le
	 * suit. `PageUi::getFeatureGroups()` (subscription), qui n'annonce la lecture des justificatifs dans les
	 * offres qu'une fois ouverts.
	 * L'offre ne se lit pas ici : elle garde le dépôt (`Proof::acceptCreate()`), et la page des justificatifs
	 * porte son affiche quand la structure ne la tient pas.
	 */
	const IS_ACTIVE = TRUE;

	public static function isActive(\structure\Structure $eStructure): bool {
		return self::IS_ACTIVE;
	}

	/**
	 * Les moyens de paiement (`payment\Method.fqn`) qui règlent une pièce selon le mode qu'elle imprime : un
	 * paiement par carte passe aussi par Stripe ou SumUp. Le point de mode de l'indice se lit là, et un
	 * Factur-X, qui donne un moyen de paiement (BT-81), se ramène au mode qui le contient.
	 */
	const PAYMENT_METHOD_FQNS = [
		Proof::TRANSFER => [\payment\MethodLib::TRANSFER],
		Proof::DIRECT_DEBIT => [\payment\MethodLib::DIRECT_DEBIT],
		Proof::CARD => \payment\MethodLib::CARDS,
		Proof::CHECK => [\payment\MethodLib::CHECK],
		Proof::CASH => [\payment\MethodLib::CASH],
		Proof::BILL_EXCHANGE => [\payment\MethodLib::BILL_EXCHANGE],
	];

	/**
	 * Aucun fichier stocké au-delà (R-04b, validé le 2026-10-03). Plus bas que le plafond
	 * d'envoi du serveur (20 Mo) : une photo est réduite dans le navigateur avant l'envoi, un PNG qui
	 * reste plus lourd y passe en JPEG, un PDF est compressé quand il le peut (R-04d) et refusé
	 * au-delà.
	 */
	const MAX_SIZE = 5 * 1024 * 1024;

	/**
	 * Poids d'un fichier au-delà duquel nginx arrête la requête avant PHP, en 413 et sans message
	 * (`client_max_body_size`) : `ProofDeposit` le juge avant d'envoyer pour dire pourquoi. La borne
	 * de nginx porte sur le corps entier, d'où la marge laissée à l'enveloppe multipart, au nom du
	 * fichier et aux autres champs.
	 */
	const UPLOAD_SIZE = \media\MediaSetting::MAX_IMAGE_SIZE * 1024 * 1024 - 64 * 1024;

	// Ghostscript sur un PDF déposé, pendant la requête de dépôt (`GhostscriptLib::run()`).
	const PDF_COMPRESS_TIMEOUT = 20; // Secondes de calcul pour compresser
	const PDF_LOCKED_TIMEOUT = 10; // Secondes de calcul pour savoir si un mot de passe est demandé
	const PDF_MESSAGES_LENGTH = 64 * 1024; // Messages lus au plus

	// Un Factur-X relu pendant la requête de la clôture, pour la période d'une ligne de report (`ReadLib::getPeriodByHash()`) :
	// node le lit en moins de 200 ms, un PDF qui le retient au-delà ne donne pas de période.
	const FACTURX_PERIOD_TIMEOUT = 3; // Secondes de lecture

	// L'IBAN d'un relevé, lu à chaque affichage de sa fiche pour présélectionner son compte (`BankStatementLib::fillProof()`).
	// Le PDF peut venir d'un inconnu, par e-mail : la borne de la file (`BankSetting::IMPORT_PDF_TEXT_TIMEOUT`) retiendrait
	// la page une minute. Au-delà de celle-ci, la personne choisit le compte elle-même.
	const STATEMENT_IBAN_TIMEOUT = 3; // Secondes de calcul

	/**
	 * Jours passés dans la corbeille avant l'effacement définitif (CL-56). La corbeille n'existe que
	 * pour une structure dont l'offre conserve les fichiers : sans elle, la suppression est immédiate.
	 */
	const TRASH_DAYS = 30;

	/** Les fichiers que l'omnibox de la liste propose à la frappe, au-delà desquels on tape plus long. */
	const OMNIBOX_FILES_MAX = 5;

	/**
	 * Mois entre la fin de conservation d'un fichier (`Proof::expiresAt`) et son effacement (D2) : le préavis
	 * de R-28, pendant lequel l'administrateur exporte ce qu'il veut garder (R-29). La conservation légale,
	 * six ans au titre du LPF L102 B, dix pour un commerçant au titre de l'article L123-22 du code de
	 * commerce, oblige la structure, pas le produit : OTF ne s'engage pas sur elle (R-27c, décidé le
	 * 03/10/2026).
	 */
	const ERASE_DELAY_MONTHS = 3;

	/**
	 * Années pendant lesquelles un fichier déposé avec Pilotage se garde : dix ans, la durée de l'article
	 * L123-22 du code de commerce, comptés de son dépôt (décidé le 2026-11-05). Ils couvrent aussi les six
	 * ans du LPF L102 B. Le passage à Pilotage y porte les fichiers déjà déposés, le retour à Gestion ne
	 * raccourcit rien.
	 */
	const STORAGE_YEARS = 10;

	/** Années pendant lesquelles un fichier déposé avec Gestion se garde, comptées de son dépôt (décidé le 2026-11-05). */
	const STORAGE_YEARS_MANAGEMENT = 2;

	/**
	 * Grand côté d'une photo, en pixels, une fois réduite à une taille de lecture confortable (R-04b) :
	 * dans le navigateur pour un JPEG ou un PNG, sur le serveur pour un HEIC qu'il ne sait pas lire
	 * (R-04c) et pour une photo reçue par e-mail (E-3).
	 */
	const PHOTO_SIZE = 2500;

	/**
	 * Petit côté, en pixels, sous lequel une photo n'est pas réduite : une longue capture ou un ticket déroulé
	 * garde un grand côté au-delà de `PHOTO_SIZE` et reste lisible. Il est sous le petit côté d'une photo au
	 * format 16:9 réduite (1 406 pixels), que cette borne ne change donc pas. Mesuré le 2026-12-24 : à 1 400
	 * pixels, une page entière de 2 880 x 16 000 garde 214 de ses 218 montants, et aucun à 450.
	 */
	const PHOTO_SIDE = 1400;

	/** Qualité du JPEG tiré d'une photo réduite ou d'un HEIC (déduit : le défaut courant d'une photo de téléphone). */
	const PHOTO_QUALITY = 85;

	/** Pages photo d'un justificatif (R-03b) : la borne publiée par Tiime, validée le 2026-10-05. */
	const MAX_FILES = 15;

	/**
	 * Ce qu'une correction change de ce que le document porte, « Payé par » compris (décidé le 2026-11-28). Chaque
	 * correction est enregistrée avec sa valeur d'avant (`securing\LogSetting::EVENT_PROOF_CORRECT`), le journal des
	 * actions la montre, l'historique de la fiche ne l'affiche pas (décidé le 2026-11-29).
	 */
	const PROPERTIES_CORRECT = ['direction', 'nature', 'thirdParty', 'siren', 'date', 'number', 'dueDate', 'amount', 'amountDueForPayment', 'currency', 'vatAutoLiquidation', 'vatByRate', 'paymentMethod', 'payer'];

	const PROOFS_PER_PAGE = 100;

	/**
	 * Mois avant la date d'une pièce où l'achat du même numéro et du même tiers est le sien
	 * (`WritingLib::getWrittenSql()`, décidé le 2026-12-22).
	 */
	const WRITTEN_BEFORE_MONTHS = 2;

	/**
	 * Justificatifs, ou biens, qu'une carte de l'étagère des dossiers montre : elle est un aperçu, son
	 * compteur dit le total et « Voir plus » mène à tout (décidé le 2026-10-16).
	 */
	const FOLDER_PREVIEW = 5;

	/**
	 * Seuils par défaut d'une structure, que l'expert module (L6-2, L6-3, tranchés le 2026-10-06) : le
	 * cumul par exercice des charges passées sans justificatif (R-65), puis la part non justifiée d'un
	 * compte, signalé au-delà des deux à la fois (R-68). Un seuil à 0 ne signale rien, et c'est le
	 * défaut depuis le 2026-11-04 : un signalement que la structure n'a pas demandé se lisait comme une
	 * anomalie de sa comptabilité.
	 */
	const MISSING_THRESHOLD = 0;
	const ACCOUNT_SHARE = 0;
	const ACCOUNT_AMOUNT = 0;

	/**
	 * Les comptes de charge dont on contrôle les justificatifs (R-76) : 60 à 67. Le 603, le 68 et le 69
	 * sont des écritures d'inventaire (variation des stocks, dotations, impôt sur les bénéfices), qu'aucune
	 * pièce externe ne justifie.
	 */
	const CONTROLLED_CLASSES = ['60', '61', '62', '63', '64', '65', '66', '67'];
	const UNCONTROLLED_CLASS = \account\AccountSetting::STOCK_VARIATION_SUPPLIES_CLASS;

	/**
	 * Parts du seuil à partir desquelles le cumul passe en orange puis en rouge, dépense en cours
	 * comprise (arbitrage sur la planche 7, le 2026-10-06).
	 */
	const MISSING_WARNING = 0.5;
	const MISSING_DANGER = 0.75;

	/**
	 * Lignes proposées au rattachement sans recherche, les plus récentes : au-delà, on cherche par
	 * libellé, montant ou date, et la recherche porte sur toutes les cibles (écart 3 de E2, accepté le
	 * 2026-10-05).
	 */
	const CANDIDATES = 30;

	/**
	 * Délai en minutes laissé à l'utilisateur entre deux pages photo avant que le justificatif parte en
	 * lecture, quand « Terminer » n'a pas été cliqué (panneau fermé, page quittée).
	 */
	const READ_DELAY = 10;

	/**
	 * Part des mots du nom du tiers à retrouver dans le nom lu pour qu'un justificatif sans SIREN le
	 * reconnaisse (`ThirdPartyLib::scoreNameMatch()`) : tous, décidé le 2026-10-07. Les
	 * opérations bancaires se contentent d'une partie des mots parce qu'elles ne font que suggérer, alors
	 * que le tiers d'un justificatif est posé et décide du doublon et de la facture reçue.
	 */
	const THIRD_PARTY_RATIO = 1.0;

	/** Durée laissée à une lecture, sous les deux heures de `QueueLib::EXPIRE` : quinze pages à l'OCR et un appel au modèle. */
	const READ_DURATION = 30 * 60;

	/**
	 * Domaine des adresses de dépôt par e-mail (E-1). Les codes du dev et de la démo sont tirés sans
	 * connaître ceux de la production : un domaine de test pour chacun garde la réception de chaque
	 * environnement chez lui, et un code tiré deux fois ne mène jamais à une structure de l'autre côté.
	 */
	const EMAIL_DOMAIN = (LIME_ENV === ENV_PROD) ? 'justifs.ouvretaferme.org' : 'justifs-test.ouvretaferme.org';

	/**
	 * E-mails qu'une adresse de dépôt traite par jour, importés ou non (décidé le 2026-10-27) : au-delà, rien
	 * n'est importé et la réponse dit de renvoyer le lendemain. Une adresse publiée par erreur ne remplit pas
	 * ainsi les justificatifs d'une structure.
	 */
	const EMAIL_PER_DAY = 50;

	/**
	 * Note de spam de Brevo au-delà de laquelle l'e-mail d'un inconnu n'est ni importé ni répondu (décidé le
	 * 2026-10-27) : répondre lui confirmerait l'adresse. Elle n'arrête pas un expéditeur que la structure connaît, membre
	 * ou adresse déjà acceptée (`EmailLib::isSenderKnown()`, décidé le 2026-12-26), dont le relevé bancaire attend alors
	 * qu'une personne l'importe (`BankStatementLib::isSenderValidated()`).
	 */
	const EMAIL_SPAM_SCORE = 5;

}
?>
