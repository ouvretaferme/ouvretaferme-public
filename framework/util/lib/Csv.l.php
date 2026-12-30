<?php
namespace util;

/**
 * Handle CSV files
 */
class CsvLib {

	/**
	 * Transform multiple rows of data into CSV.
	 * Example: array[[1,2,3],array[4,5,6],array[7,8,9]]
	 *
	 * @param array $lines The different lines, in an array of arrays
	 * @return string The CSV formated data
	 */
	public static function toCsv(array $lines = [], string $separator = ';'): string {

		$stream = @fopen('php://temp', 'r+');

		foreach($lines as $line) {
			fputcsv($stream, self::neutralizeFormulas($line), $separator, escape: '');
		}

		rewind($stream);

		$csv = stream_get_contents($stream);

		fclose($stream);

		return $csv;
	}

	/**
	 * Excel and LibreOffice run a cell that starts with =, +, -, @, a tab or a carriage return as a formula
	 * when the file is opened: such a cell is prefixed with an apostrophe. A plain number, or numbers separated by
	 * semicolons such as a GPS point « -21.11514 ; 55.53638 », is left alone: digits and signs cannot call anything
	 */
	public static function neutralizeFormulas(array $line): array {

		foreach($line as $key => $cell) {

			if(
				is_string($cell) and
				preg_match('/^[=+\-@\t\r]/', $cell) === 1 and
				preg_match('/^[+-]?[0-9]+([.,][0-9]+)?( ?; ?[+-]?[0-9]+([.,][0-9]+)?)*$/', $cell) === 0
			) {
				$line[$key] = "'".$cell;
			}

		}

		return $line;

	}

	/**
	 * Convert CSV file into an array
	 *
	 * @param string $path Path to CSV file
	 * @param string $separator CSV separator character
	 * @return array
	 */
	public static function parseCsv(string $path, string $separator = ';'): array {

		$content = file_get_contents($path);

		if($content === FALSE) {
			return [];
		}

		$stream = fopen('php://temp', 'r+');

		fwrite($stream, self::normalizeLineEndings($content));
		rewind($stream);

		$lines = [];

		while(($line = fgetcsv($stream, 0, $separator, '"', escape: '')) !== FALSE) {
			$lines[] = $line;
		}

		fclose($stream);

		return $lines;
	}

	/**
	 * Excel's « CSV (Macintosh) » ends its rows with a lone carriage return, that fgetcsv() does not read as a row
	 * ending. Quoted cells do not count: their line breaks say nothing about how rows end
	 */
	public static function normalizeLineEndings(string $content): string {

		$outside = preg_replace('/"[^"]*+"/', '', $content);

		if(str_contains($outside, "\r") and str_contains($outside, "\n") === FALSE) {
			return str_replace("\r", "\n", $content);
		}

		return $content;

	}

}

?>
