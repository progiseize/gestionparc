<?php
/* Copyright (C) 2024 Anthony Damhet  <a.damhet@progiseize.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

// avoid timeout for big export
set_time_limit(0);

require_once DOL_DOCUMENT_ROOT . '/core/modules/export/modules_export.php';
include_once DOL_DOCUMENT_ROOT . '/core/modules/export/export_excel2007.modules.php';
dol_include_once('/gestionparc/class/gestionparcphoto.class.php');

use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Class to build Excel export files for GestionParc verification reports.
 */
class GestionParcExport extends ExportExcel2007
{
	// ── Palette ─────────────────────────────────────────────────────────────
	const COLOR_TITLE_BG    = 'FF173652'; // dark blue — title bar
	const COLOR_TITLE_FG    = 'FFFFFFFF'; // white
	const COLOR_INFO_BG     = 'FFFFFFFF'; // white — header info rows (no tint)
	const COLOR_INFO_LABEL  = 'FF173652'; // dark blue — label text
	const COLOR_INFO_VALUE  = 'FF333333'; // dark grey — value text
	const COLOR_LOGO_BG     = 'FFFFFFFF'; // white — logo zone
	const COLOR_COLHDR_BG   = 'FF173652'; // dark blue — column header row
	const COLOR_COLHDR_FG   = 'FFFFFFFF'; // white
	const COLOR_ROW_ODD     = 'FFF5F5F5'; // light grey — alternate data rows
	const COLOR_SUMMARY_BG  = 'FFE8E8E8'; // light grey — summary row
	const COLOR_BORDER_DARK = 'FF173652'; // dark blue — outer borders
	const COLOR_BORDER_SOFT = 'FFD0D0D0'; // grey — inner cell borders

	// Fixed total width of a table (Excel units), whatever its number of columns.
	// Printed on A4 portrait, one page wide, with the PDF margins, Excel then scales
	// the sheet to ~71 %: the 12 pt body comes out at ~8.5 pt, like the PDF export.
	const TABLE_WIDTH = 120;

	// Print margins (inches): 15 mm left and right, as in the PDF export
	const PRINT_MARGIN_X      = 0.59;
	const PRINT_MARGIN_TOP    = 0.59;
	const PRINT_MARGIN_BOTTOM = 0.71;

	// ── Column index helper ──────────────────────────────────────────────────

	/**
	 * Convert a 0-based column index to an Excel column letter (A, B, …, Z, AA, …).
	 * Uses PhpSpreadsheet — no 26-column limit.
	 */
	public function col($index0)
	{
		return Coordinate::stringFromColumnIndex($index0 + 1);
	}

	/**
	 * Column widths reaching a constant total width (TABLE_WIDTH).
	 * A=10 (number), B=26 (product), C=20 (MES) are fixed because the header relies on
	 * them (logo on A:B, labels in C); the next columns share the rest equally. With
	 * 3 columns or less, the last one is stretched to the total width.
	 *
	 * @param int $n  Nombre de colonnes de données
	 * @return float[]  Largeurs indexées 0..n-1 (somme = TABLE_WIDTH si n >= 1)
	 */
	public function dataColWidths($n)
	{
		$n = (int) $n;
		if ($n <= 0) return array();

		$base = array(10, 26, 20);
		$w = array();
		for ($i = 0; $i < min($n, 3); $i++) $w[$i] = $base[$i];

		$rest = $n - 3;
		if ($rest > 0) {
			$remaining = self::TABLE_WIDTH - array_sum($w);
			$each = max(12, $remaining / $rest);
			for ($i = 3; $i < $n; $i++) $w[$i] = round($each, 2);
		} else {
			// <= 3 colonnes : on étire la dernière pour atteindre la largeur totale
			$sum = array_sum($w);
			if ($sum < self::TABLE_WIDTH) $w[$n - 1] += (self::TABLE_WIDTH - $sum);
		}
		return $w;
	}

	/**
	 * Hauteur de ligne (pt) calée sur le retour à la ligne réel de chaque cellule,
	 * d'après la largeur de colonne effective. ~0,92 caractère par unité de largeur
	 * (police 12). 24pt = 1 ligne, +16pt par ligne supplémentaire.
	 *
	 * @param array $values  Valeurs de la ligne
	 * @param array $widths  Largeurs effectives par colonne (0-based)
	 * @return int
	 */
	protected function computeRowHeight(array $values, array $widths)
	{
		$max_lines = 1;
		foreach (array_values($values) as $i => $v) {
			$wd  = isset($widths[$i]) ? $widths[$i] : 20;
			$n   = $this->countLines($v, $wd * 0.92);
			if ($n > $max_lines) $max_lines = $n;
		}
		return (int) max(24, 24 + ($max_lines - 1) * 16);
	}

	/**
	 * Number of lines of a wrapped text: words go to the next line as Excel does,
	 * a word longer than a line is split.
	 *
	 * @param string $text
	 * @param float  $cpl  Characters per line
	 * @return int
	 */
	protected function countLines($text, $cpl)
	{
		$cpl = max(1, (int) floor($cpl));
		$lines = 0;
		foreach (explode("\n", str_replace(array("\r\n", "\r"), "\n", (string) $text)) as $paragraph) {
			$lines++;
			$len = 0;
			foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) as $word) {
				$wl = mb_strlen($word);
				if ($len > 0 && $len + 1 + $wl > $cpl) {
					$lines++;
					$len = 0;
				}
				$len += ($len > 0 ? 1 : 0) + $wl;
				while ($len > $cpl) {
					$lines++;
					$len -= $cpl;
				}
			}
		}

		return max(1, $lines);
	}

	/**
	 * Width of each cell of a table row: the last cell spans the remaining columns
	 * when the row has fewer cells than the sheet (consolidated sheet).
	 *
	 * @param int $ncol        Cells in the row
	 * @param int $sheet_cols  Columns of the sheet
	 * @return float[]
	 */
	protected function cellWidths($ncol, $sheet_cols)
	{
		$widths = $this->dataColWidths(max($ncol, $sheet_cols));
		$eff = array();
		for ($i = 0; $i < $ncol; $i++) {
			$eff[$i] = isset($widths[$i]) ? $widths[$i] : 20;
		}
		if ($ncol > 0 && $sheet_cols > $ncol) {
			$eff[$ncol - 1] = array_sum(array_slice($widths, $ncol - 1));
		}

		return $eff;
	}

	/**
	 * Width of a column as set on the sheet, or the sheet default width.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param string $col  Column letter
	 * @return float
	 */
	protected function colWidth($sheet, $col)
	{
		$dims = $sheet->getColumnDimensions();
		$w = isset($dims[$col]) ? $dims[$col]->getWidth() : -1;
		if ($w <= 0) $w = $sheet->getDefaultColumnDimension()->getWidth();

		return $w > 0 ? $w : 9.14;
	}

	/**
	 * Total width of the columns $from to $to (letters, inclusive).
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param string $from
	 * @param string $to
	 * @return float
	 */
	protected function rangeWidth($sheet, $from, $to)
	{
		$sum = 0;
		$last = Coordinate::columnIndexFromString($to);
		for ($i = Coordinate::columnIndexFromString($from); $i <= $last; $i++) {
			$sum += $this->colWidth($sheet, Coordinate::stringFromColumnIndex($i));
		}

		return $sum;
	}

	// ── Style helpers ────────────────────────────────────────────────────────

	protected function applyFill($sheet, $range, $argb)
	{
		$sheet->getStyle($range)->getFill()
			->setFillType(Fill::FILL_SOLID)
			->getStartColor()->setARGB($argb);
	}

	protected function applyFontColor($sheet, $range, $argb)
	{
		$sheet->getStyle($range)->getFont()->getColor()->setARGB($argb);
	}

	protected function applyBorderOutline($sheet, $range, $style = Border::BORDER_THIN, $argb = self::COLOR_BORDER_SOFT)
	{
		$sheet->getStyle($range)->getBorders()->getOutline()
			->setBorderStyle($style)->getColor()->setARGB($argb);
	}

	public function applyBorderAll($sheet, $range, $style = Border::BORDER_THIN, $argb = self::COLOR_BORDER_SOFT)
	{
		$sheet->getStyle($range)->getBorders()->getAllBorders()
			->setBorderStyle($style)->getColor()->setARGB($argb);
	}

	/**
	 * Convert Excel column width units to pixels.
	 * 1 unit ≈ 9.1 pixels for 12pt font (higher than standard 7.1 for 11pt).
	 */
	protected function getPixelsFromWidth($units)
	{
		return $units * 9.1;
	}

	/**
	 * Convert Excel row height points to pixels.
	 * 1 point = 1.333 pixels.
	 */
	protected function getPixelsFromHeight($points)
	{
		return $points * 1.333;
	}

	// ── Sheet setup ──────────────────────────────────────────────────────────

	/**
	 * Initialise a worksheet: tab title, column widths (see dataColWidths()), print settings.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param string $title         Tab label (truncated to 31 chars)
	 * @param int    $nb_data_cols  Total data columns (data fields + verif col)
	 */
	public function setupSheet($sheet, $title, $nb_data_cols)
	{
		$sheet->setTitle(mb_strtoupper(mb_substr($title, 0, 31)));

		// Largeurs de colonnes fixes : tous les tableaux font la même largeur totale
		// (A,B,C gardent leurs largeurs pour ne pas casser l'en-tête ; les colonnes
		// suivantes se répartissent le reste pour atteindre TABLE_WIDTH).
		foreach ($this->dataColWidths($nb_data_cols) as $i => $wd) {
			$sheet->getColumnDimension($this->col($i))->setWidth($wd);
		}

		$sheet->getDefaultRowDimension()->setRowHeight(24);
		$this->workbook->getDefaultStyle()->getAlignment()
			->setVertical(Alignment::VERTICAL_CENTER);
		$this->workbook->getDefaultStyle()->getFont()->setSize(12); // Set base font larger

		$sheet->getSheetView()->setZoomScale(110); // Native zoom level for better viewing on screen

		$this->applyPrintSetup($sheet);
	}

	/**
	 * Print settings shared by every sheet: A4 portrait, one page wide, PDF margins.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 */
	protected function applyPrintSetup($sheet)
	{
		$ps = $sheet->getPageSetup();
		$ps->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
		$ps->setPaperSize(PageSetup::PAPERSIZE_A4);
		$ps->setFitToPage(true);
		$ps->setFitToWidth(1);
		$ps->setFitToHeight(0);

		$margins = $sheet->getPageMargins();
		$margins->setLeft(self::PRINT_MARGIN_X);
		$margins->setRight(self::PRINT_MARGIN_X);
		$margins->setTop(self::PRINT_MARGIN_TOP);
		$margins->setBottom(self::PRINT_MARGIN_BOTTOM);
		$margins->setHeader(0.3);
		$margins->setFooter(0.3);

		$sheet->getHeaderFooter()->setOddFooter('&C&P / &N');
	}

	/**
	 * Start a new printed page at $row (the organs of the consolidated sheet each
	 * start on a new page, as in the PDF export).
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int $row
	 */
	public function addPageBreakBefore($sheet, $row)
	{
		if ($row > 1) $sheet->setBreak('A'.($row - 1), Worksheet::BREAK_ROW);
	}

	/**
	 * Repeat a row (column headers) at the top of every printed page.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int $row
	 */
	public function repeatRowOnPrint($sheet, $row)
	{
		$sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($row, $row);
	}

	// ── Header ───────────────────────────────────────────────────────────────

	/**
	 * Render the report header block.
	 *
	 * The header spans exactly the data table width (minimum 5 cols = A:E so
	 * the D:last merged value cell always has room). This avoids an empty column
	 * appearing beyond the data table.
	 *
	 * Layout:
	 *   Row  1  │ [RAPPORT DE VERIFICATION 2025 — A:F merged, dark blue]
	 *   Row  2  │ Logo (A:B) │ C=label bold │ D=value │ E:F=bg only
	 *   Row  3  │ Logo       │ Technicien
	 *   Row  4  │ Logo       │ Commercial
	 *   Row  5  │ Logo       │ Client
	 *   Row  6  │ Logo       │ Adresse client
	 *   Row  7  │ Logo       │ Tél
	 *   Row  8  │ Soc. name  │ Code client
	 *   Row  9  │ Soc. addr  │ Type d'organe
	 *   Row 10  │ (spacer)
	 *   → returns row 11 (ready for column headers)
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int     $row_start
	 * @param int     $nb_data_cols  (used to size the separator line below header)
	 * @param Societe $customer
	 * @param string  $parclabel
	 * @return int  First row after the header block
	 */
	public function customHeader($sheet, $row_start, $nb_data_cols, $customer, $parclabel = '', $inter_date = null, $intervenant_name = null, $commercial_name = null, $extra_rows = array(), $header_override = array())
	{
		global $mysoc, $user, $conf, $langs;

		// Header spans exactly the data table width (A to H_LAST), min Col D (index 3)
		$h_col_idx = max($nb_data_cols - 1, 3);
		$H_LAST    = $this->col($h_col_idx);

		$row = $row_start;

		// ── Row 1 : Title ────────────────────────────────────────────────
		$title_range = 'A' . $row . ':' . $H_LAST . $row;
		$sheet->mergeCells($title_range);
		$title_year = !empty($inter_date) ? dol_print_date($inter_date, '%Y') : date('Y');
		$sheet->setCellValue('A' . $row, $langs->transnoentities('gp_advexp_title') . ' ' . $title_year);
		$this->applyFill($sheet, $title_range, self::COLOR_TITLE_BG);
		$this->applyFontColor($sheet, $title_range, self::COLOR_TITLE_FG);
		$sheet->getStyle($title_range)->getFont()->setBold(true)->setSize(20);
		$sheet->getStyle($title_range)->getAlignment()
			->setHorizontal(Alignment::HORIZONTAL_CENTER)
			->setVertical(Alignment::VERTICAL_CENTER);
		$sheet->getRowDimension($row)->setRowHeight(48);
		$row++;

		// ── Rows 2-6 : Logo zone (A:B merged for 5 rows) ────────────────
		$logo_start = $row;
		$logo_end   = $row + 4;
		$sheet->mergeCells('A' . $logo_start . ':B' . $logo_end);
		$this->applyFill($sheet, 'A' . $logo_start . ':B' . $logo_end, self::COLOR_LOGO_BG);

		if (!empty($mysoc->logo) && is_readable($conf->mycompany->dir_output . '/logos/' . $mysoc->logo)) {
			$logo_path = $conf->mycompany->dir_output . '/logos/' . $mysoc->logo;
			$target_height_px = 80;

			// Detect original logo size to calculate scaled width
			$size = getimagesize($logo_path);
			$orig_w = $size[0];
			$orig_h = $size[1];
			$target_width_px = ($orig_w / $orig_h) * $target_height_px;

			// Logo zone: columns A:B, 5 rows at the default height (24pt)
			$container_w_px = $this->getPixelsFromWidth($this->colWidth($sheet, 'A') + $this->colWidth($sheet, 'B'));
			$container_h_px = $this->getPixelsFromHeight(5 * 24);

			// Center it!
			$offX = max(0, ($container_w_px - $target_width_px) / 2);
			$offY = max(0, ($container_h_px - $target_height_px) / 2);

			$this->addImage(
				'A' . $logo_start,
				$logo_path,
				'Logo',
				'Logo',
				$target_height_px,
				$offX,
				$offY
			);
		} else {
			$sheet->setCellValue('A' . $logo_start, $mysoc->nom);
			$sheet->getStyle('A' . $logo_start)->getFont()->setBold(true)->setSize(16);
			$sheet->getStyle('A' . $logo_start)->getAlignment()
				->setHorizontal(Alignment::HORIZONTAL_CENTER)
				->setVertical(Alignment::VERTICAL_CENTER)
				->setWrapText(true);
		}

		// Prepare Company Name and Address coordinates
		$company_name_row = $row + 5;
		$company_addr1 = $row + 6;
		$company_zip = $row + 7;
		$company_phone_start = $row + 8;
		$company_phone_end = $row + 8;

		$sheet->mergeCells('A' . $company_name_row . ':B' . $company_name_row);
		$sheet->setCellValue('A' . $company_name_row, $mysoc->nom);
		$sheet->getStyle('A' . $company_name_row)->getFont()->setBold(true)->setSize(13);
		$sheet->getStyle('A' . $company_name_row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setShrinkToFit(true);
		$this->applyFill($sheet, 'A' . $company_name_row . ':B' . $company_name_row, self::COLOR_LOGO_BG);

		$sheet->mergeCells('A' . $company_addr1 . ':B' . $company_addr1);
		$sheet->setCellValue('A' . $company_addr1, $mysoc->address);
		$sheet->getStyle('A' . $company_addr1)->getFont()->setSize(11);
		$sheet->getStyle('A' . $company_addr1)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setShrinkToFit(true);
		$this->applyFill($sheet, 'A' . $company_addr1 . ':B' . $company_addr1, self::COLOR_LOGO_BG);

		$sheet->mergeCells('A' . $company_zip . ':B' . $company_zip);
		$sheet->setCellValue('A' . $company_zip, trim($mysoc->zip . ' ' . $mysoc->town));
		$sheet->getStyle('A' . $company_zip)->getFont()->setSize(11);
		$sheet->getStyle('A' . $company_zip)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setShrinkToFit(true);
		$this->applyFill($sheet, 'A' . $company_zip . ':B' . $company_zip, self::COLOR_LOGO_BG);

		$sheet->mergeCells('A' . $company_phone_start . ':B' . $company_phone_end);
		$contact_info = trim($mysoc->phone . ' - ' . $mysoc->email, ' -');
		$sheet->setCellValue('A' . $company_phone_start, $contact_info);
		$sheet->getStyle('A' . $company_phone_start)->getFont()->setSize(11);
		$sheet->getStyle('A' . $company_phone_start)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setShrinkToFit(true);
		$this->applyFill($sheet, 'A' . $company_phone_start . ':B' . $company_phone_end, self::COLOR_LOGO_BG);

		// ── Info rows alongside the logo (C=label, D=value, E:H_LAST=bg) ─────
		$date_ts = !empty($inter_date) ? $inter_date : dol_stringtotime(date('Y-m-d'));
		$this->writeInfoRow(
			$sheet,
			$row,
			$H_LAST,
			$langs->transnoentities('gp_advexp_datevisit'),
			dol_print_date($date_ts, '%d/%m/%Y')
		);
		$row++;

		$intervenant_value = ($intervenant_name !== null && $intervenant_name !== '') ? $intervenant_name : trim($user->firstname . ' ' . $user->lastname);
		$this->writeInfoRow(
			$sheet,
			$row,
			$H_LAST,
			$langs->transnoentities('gp_advexp_user'),
			$intervenant_value
		);
		$row++;

		if ($commercial_name !== null && $commercial_name !== '') {
			$commercial_value = $commercial_name;
		} else {
			$salesrep_parts = array();
			foreach ($customer->getSalesRepresentatives($user) as $sr) {
				$salesrep_parts[] = trim($sr['firstname'] . ' ' . $sr['lastname']);
			}
			$commercial_value = implode(' / ', $salesrep_parts);
		}
		$this->writeInfoRow(
			$sheet,
			$row,
			$H_LAST,
			$langs->transnoentities('gp_advexp_commercial'),
			$commercial_value
		);
		$row++;

		// Empty row (saut de ligne) separating visit details from customer details
		$this->writeInfoRow($sheet, $row, $H_LAST, '', '');
		$row++;

		$this->writeInfoRow(
			$sheet,
			$row,
			$H_LAST,
			$langs->transnoentities('Customer'),
			(!empty($header_override['client']) ? $header_override['client'] : $customer->nom)
		);
		$row++;

		$client_address = !empty($header_override['address']) ? $header_override['address'] : trim($customer->address . ', ' . $customer->zip . ' ' . $customer->town, ', ');
		$this->writeInfoRow(
			$sheet,
			$row,
			$H_LAST,
			$langs->transnoentities('Address'),
			$client_address
		);
		$row++;

		$this->writeInfoRow(
			$sheet,
			$row,
			$H_LAST,
			$langs->transnoentities('Phone'),
			(!empty($header_override['phone']) ? $header_override['phone'] : (!empty($customer->phone) ? $customer->phone : '—'))
		);
		$row++;

		$this->writeInfoRow(
			$sheet,
			$row,
			$H_LAST,
			$langs->transnoentities('CustomerCode'),
			(!empty($header_override['code_client']) ? $header_override['code_client'] : $customer->code_client)
		);
		$row++;

		if (!empty($parclabel)) {
			$this->writeInfoRow(
				$sheet,
				$row,
				$H_LAST,
				$langs->transnoentities('gp_advexp_parctype'),
				$parclabel
			);
			$row++;
		}

		// Champs personnalisés (bas du header)
		if (!empty($extra_rows) && is_array($extra_rows)) {
			foreach ($extra_rows as $extra_row) {
				$this->writeInfoRow(
					$sheet,
					$row,
					$H_LAST,
					$extra_row['label'],
					$extra_row['value']
				);
				$row++;
			}
		}

		if (empty($parclabel)) {
			// Always add one empty spacer row at the bottom of the master header block 
			// to ensure the left-side company info is fully enclosed and has padding.
			$this->writeInfoRow($sheet, $row, $H_LAST, '', '');
			$row++;
		}

		// ── Outer border around the whole header block (A:F) ────────────
		$this->applyBorderOutline(
			$sheet,
			'A' . $row_start . ':' . $H_LAST . ($row - 1),
			Border::BORDER_MEDIUM,
			self::COLOR_BORDER_DARK
		);
		// Thick bottom border on the header block as visual separator
		$sheet->getStyle('A' . ($row - 1) . ':' . $H_LAST . ($row - 1))
			->getBorders()->getBottom()
			->setBorderStyle(Border::BORDER_MEDIUM)
			->getColor()->setARGB(self::COLOR_BORDER_DARK);

		// ── Empty spacer row between header and data table ───────────────
		$sheet->getRowDimension($row)->setRowHeight(24);
		$row++;

		return $row;
	}

	/**
	 * Write a section title bar for consolidated reports.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int    $row
	 * @param int    $nb_data_cols
	 * @param string $label
	 * @return int  Next row
	 */
	public function writeSectionTitle($sheet, $row, $nb_data_cols, $label)
	{
		$h_col_idx = $nb_data_cols - 1;
		$last  = $this->col($h_col_idx);
		$range = 'A' . $row . ':' . $last . $row;
		$sheet->mergeCells($range);
		$title_text = 'ORGANE CONTRÔLÉ : ' . mb_strtoupper($label);
		$sheet->setCellValue('A' . $row, $title_text);
		$this->applyFill($sheet, $range, self::COLOR_TITLE_BG);
		$this->applyFontColor($sheet, $range, self::COLOR_TITLE_FG);
		$sheet->getStyle($range)->getFont()->setBold(true)->setSize(14);
		$sheet->getStyle($range)->getAlignment()
			->setHorizontal(Alignment::HORIZONTAL_LEFT)
			->setVertical(Alignment::VERTICAL_CENTER)
			->setIndent(1);
		$this->applyBorderOutline($sheet, $range, Border::BORDER_MEDIUM, self::COLOR_BORDER_DARK);
		$sheet->getRowDimension($row)->setRowHeight(30);
		return $row + 1;
	}

	/**
	 * Write the "OBSERVATIONS" block: the comment typed in the verification
	 * close pop-up, right under the header block. Nothing is written when the
	 * field is empty.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int    $row
	 * @param int    $nb_data_cols
	 * @param string $text
	 * @return int  Next row
	 */
	public function writeObservations($sheet, $row, $nb_data_cols, $text)
	{
		global $langs;

		// Le champ passe par restricthtml : on ramène les <br> à des sauts de ligne
		// et on retire le balisage résiduel avant de décoder les entités.
		$text = preg_replace('/<br\s*\/?>/i', "\n", (string) $text);
		$text = trim(dol_html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5));
		if ($text === '') return $row;

		$last = $this->col(max($nb_data_cols - 1, 3));

		// Bandeau de titre
		$title_range = 'A'.$row.':'.$last.$row;
		$sheet->mergeCells($title_range);
		$sheet->setCellValue('A'.$row, mb_strtoupper($langs->transnoentities('gp_advexp_observations')));
		$this->applyFill($sheet, $title_range, self::COLOR_TITLE_BG);
		$this->applyFontColor($sheet, $title_range, self::COLOR_TITLE_FG);
		$sheet->getStyle($title_range)->getFont()->setBold(true)->setSize(14);
		$sheet->getStyle($title_range)->getAlignment()
			->setHorizontal(Alignment::HORIZONTAL_CENTER)
			->setVertical(Alignment::VERTICAL_CENTER);
		$sheet->getRowDimension($row)->setRowHeight(28);
		$row++;

		// Corps : cellule fusionnée, texte renvoyé à la ligne
		$body_range = 'A'.$row.':'.$last.$row;
		$sheet->mergeCells($body_range);
		$sheet->setCellValueExplicit('A'.$row, $text, DataType::TYPE_STRING);
		$sheet->getStyle($body_range)->getFont()->setSize(12);
		$this->applyFontColor($sheet, $body_range, self::COLOR_INFO_VALUE);
		$sheet->getStyle($body_range)->getAlignment()
			->setHorizontal(Alignment::HORIZONTAL_LEFT)
			->setVertical(Alignment::VERTICAL_TOP)
			->setWrapText(true)
			->setIndent(1);

		// Excel does not auto-fit merged cells: height from the number of wrapped
		// lines, ~0.76 character per width unit at 12 pt.
		$lines = $this->countLines($text, max(20, $this->rangeWidth($sheet, 'A', $last) * 0.76));
		$sheet->getRowDimension($row)->setRowHeight(max(30, $lines * 16 + 8));

		$this->applyBorderOutline($sheet, 'A'.($row - 1).':'.$last.$row, Border::BORDER_MEDIUM, self::COLOR_BORDER_DARK);
		$row++;

		// Ligne d'aération avant le tableau suivant
		$sheet->getRowDimension($row)->setRowHeight(24);

		return $row + 1;
	}

	/**
	 * Write one header info row.
	 *
	 * Fixed 2-column layout inside the header block:
	 *   C = label (bold, dark navy)
	 *   D = value (normal, near-black)
	 *   E:H_LAST = empty cells with the same info background (visual fill only)
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int    $row
	 * @param string $h_last   Last column letter of the header block (always 'F')
	 * @param string $label
	 * @param string $value
	 */
	protected function writeInfoRow($sheet, $row, $h_last, $label, $value, $val_align = 'left')
	{
		// Label cell (C ONLY - no merge with D). Retour à la ligne pour les libellés
		// longs (ex. "Référentiel de conformité") qui dépassent la largeur de la colonne C.
		$sheet->setCellValue('C' . $row, $label);
		$sheet->getStyle('C' . $row)->getFont()->setBold(true)->setSize(13);
		$this->applyFontColor($sheet, 'C' . $row, self::COLOR_INFO_LABEL);
		$sheet->getStyle('C' . $row)->getAlignment()
			->setVertical(Alignment::VERTICAL_CENTER)
			->setWrapText(true);

		// Value cell (D:h_last merged)
		$val_range = 'D' . $row . ':' . $h_last . $row;
		$sheet->mergeCells($val_range);
		$sheet->setCellValue('D' . $row, $value);
		$sheet->getStyle('D' . $row)->getFont()->setSize(13);
		$this->applyFontColor($sheet, 'D' . $row, self::COLOR_INFO_VALUE);
		$align_horiz = ($val_align === 'right') ? Alignment::HORIZONTAL_RIGHT : Alignment::HORIZONTAL_LEFT;
		$sheet->getStyle('D' . $row)->getAlignment()
			->setHorizontal($align_horiz)
			->setVertical(Alignment::VERTICAL_CENTER)
			->setWrapText(true);

		// Excel auto-fit row height does not work on merged cells: estimate it from
		// the wrapping of the value (D:h_last, 13 pt) and of the label (C, 13 pt bold).
		$value_cpl = max(10, $this->rangeWidth($sheet, 'D', $h_last) * 0.75);
		$label_cpl = max(5, $this->colWidth($sheet, 'C') * 0.85);
		$lines = max($this->countLines($value, $value_cpl), $this->countLines($label, $label_cpl));
		$estimated_height = max(24, $lines * 18 + 6);
		$sheet->getRowDimension($row)->setRowHeight($estimated_height);

		if ($val_align === 'right') {
			$sheet->getStyle('D' . $row)->getAlignment()->setIndent(1);
		}

		// Background on the full info zone (C:h_last)
		$info_range = 'C' . $row . ':' . $h_last . $row;
		$this->applyFill($sheet, $info_range, self::COLOR_INFO_BG);

		// Subtle bottom border on the info zone
		$sheet->getStyle($info_range)->getBorders()->getBottom()
			->setBorderStyle(Border::BORDER_HAIR)
			->getColor()->setARGB(self::COLOR_BORDER_SOFT);

		// Left border on C (separator between logo and info)
		$sheet->getStyle('C' . $row)->getBorders()->getLeft()
			->setBorderStyle(Border::BORDER_THIN)
			->getColor()->setARGB(self::COLOR_BORDER_DARK);
	}

	// ── Column headers ───────────────────────────────────────────────────────

	/**
	 * Write the styled column header row.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int   $row
	 * @param array $col_labels  Ordered list of column labels
	 * @return int  Next row number
	 */
	public function writeColumnHeaders($sheet, $row, array $col_labels, $sheet_cols = 0)
	{
		$col_labels = array_values($col_labels);
		$ncol = count($col_labels);
		if ($sheet_cols < $ncol) $sheet_cols = $ncol;

		$col_idx = 0;
		foreach ($col_labels as $label) {
			$cell = $this->col($col_idx) . $row;
			$sheet->setCellValue($cell, $label);
			$this->applyFill($sheet, $cell, self::COLOR_COLHDR_BG);
			$this->applyFontColor($sheet, $cell, self::COLOR_COLHDR_FG);
			$sheet->getStyle($cell)->getFont()->setBold(true)->setSize(13);
			$sheet->getStyle($cell)->getAlignment()
				->setHorizontal(Alignment::HORIZONTAL_CENTER)
				->setVertical(Alignment::VERTICAL_CENTER)
				->setWrapText(true);
			// White inner borders between columns
			$sheet->getStyle($cell)->getBorders()->getAllBorders()
				->setBorderStyle(Border::BORDER_THIN)
				->getColor()->setARGB(self::COLOR_BORDER_DARK);
			$col_idx++;
		}

		// Fusion de la dernière colonne d'en-tête sur les colonnes restantes (consolidé)
		if ($sheet_cols > $ncol) {
			for ($k = $ncol; $k < $sheet_cols; $k++) {
				$c2 = $this->col($k) . $row;
				$this->applyFill($sheet, $c2, self::COLOR_COLHDR_BG);
				$sheet->getStyle($c2)->getBorders()->getAllBorders()
					->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB(self::COLOR_BORDER_DARK);
			}
			$sheet->mergeCells($this->col($ncol - 1) . $row . ':' . $this->col($sheet_cols - 1) . $row);
		}

		// Height for the longest wrapped label (13 pt bold, ~0.85 character per width unit)
		$lines = 1;
		foreach ($this->cellWidths($ncol, $sheet_cols) as $i => $wd) {
			$lines = max($lines, $this->countLines($col_labels[$i], $wd * 0.85));
		}
		$sheet->getRowDimension($row)->setRowHeight(max(28, $lines * 17 + 6));
		return $row + 1;
	}

	// ── Data rows ────────────────────────────────────────────────────────────

	/**
	 * Write one styled data row with alternating colours.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int        $row
	 * @param array      $values      Cell values (without the verif column)
	 * @param bool|null  $isVerified  true/false = status ; null = empty fill row
	 * @param bool       $isOdd       Odd row → light blue background
	 * @param array      $align_map   0-based col index => 'left'|'center'|'right'
	 * @return int  Next row number
	 */
	public function writeDataRow($sheet, $row, array $values, $isOdd, array $align_map = array(), $sheet_cols = 0)
	{
		$row_bg = $isOdd ? self::COLOR_ROW_ODD : 'FFFFFFFF';
		$values = array_values($values);
		$ncol   = count($values);
		if ($sheet_cols < $ncol) $sheet_cols = $ncol;

		// Hauteur adaptée au retour à la ligne réel de chaque cellule
		$sheet->getRowDimension($row)->setRowHeight($this->computeRowHeight($values, $this->cellWidths($ncol, $sheet_cols)));

		$col_idx = 0;
		foreach ($values as $value) {
			$cell = $this->col($col_idx) . $row;
			$sheet->setCellValue($cell, $value);
			$sheet->getStyle($cell)->getFont()->setSize(12);
			$this->applyFill($sheet, $cell, $row_bg);

			// Retour à la ligne sur les colonnes texte (pas le Numéro)
			$wrap = ($col_idx !== 0);
			$sheet->getStyle($cell)->getAlignment()
				->setWrapText($wrap)
				->setVertical(Alignment::VERTICAL_CENTER);
			$sheet->getStyle($cell)->getBorders()->getAllBorders()
				->setBorderStyle(Border::BORDER_HAIR)
				->getColor()->setARGB(self::COLOR_BORDER_SOFT);
			$sheet->getStyle($cell)->getBorders()->getLeft()
				->setBorderStyle(Border::BORDER_THIN)
				->getColor()->setARGB(self::COLOR_BORDER_SOFT);

			// Alignment logic: use the provided map or auto-detect numeric/date values
			$h = Alignment::HORIZONTAL_LEFT;
			if (!empty($align_map[$col_idx])) {
				switch ($align_map[$col_idx]) {
					case 'center':
						$h = Alignment::HORIZONTAL_CENTER;
						break;
					case 'right':
						$h = Alignment::HORIZONTAL_RIGHT;
						break;
				}
			} else {
				$clean_val = trim((string) $value);
				if (is_numeric($clean_val) || preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $clean_val)) {
					$h = Alignment::HORIZONTAL_CENTER;
				}
			}
			$sheet->getStyle($cell)->getAlignment()->setHorizontal($h);
			$col_idx++;
		}

		// Fusion de la dernière cellule sur les colonnes restantes (sections plus
		// courtes de la feuille consolidée) pour conserver la même largeur totale.
		if ($sheet_cols > $ncol) {
			for ($k = $ncol; $k < $sheet_cols; $k++) {
				$c2 = $this->col($k) . $row;
				$this->applyFill($sheet, $c2, $row_bg);
				$sheet->getStyle($c2)->getBorders()->getAllBorders()
					->setBorderStyle(Border::BORDER_HAIR)->getColor()->setARGB(self::COLOR_BORDER_SOFT);
			}
			$sheet->mergeCells($this->col($ncol - 1) . $row . ':' . $this->col($sheet_cols - 1) . $row);
		}

		return $row + 1;
	}

	// ── Summary row ──────────────────────────────────────────────────────────

	/**
	 * Write the summary row below the data table.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int $row
	 * @param int $verified
	 * @param int $total
	 * @param int $nb_data_cols  Total columns (data fields + verif col)
	 * @return int  Next row number
	 */
	public function writeSummaryRow($sheet, $row, $verified, $total, $nb_data_cols)
	{
		$last  = $this->col($nb_data_cols - 1);
		$range = 'A' . $row . ':' . $last . $row;
		$sheet->mergeCells($range);
		$sheet->setCellValue('A' . $row, $verified . ' / ' . $total . ' élément(s) vérifié(s)');
		$this->applyFill($sheet, $range, self::COLOR_SUMMARY_BG);
		$this->applyFontColor($sheet, $range, self::COLOR_INFO_LABEL);
		$sheet->getStyle($range)->getFont()->setBold(true)->setSize(13);
		$sheet->getStyle($range)->getAlignment()
			->setHorizontal(Alignment::HORIZONTAL_RIGHT)
			->setVertical(Alignment::VERTICAL_CENTER)
			->setIndent(2); // Margin at the right
		$this->applyBorderOutline($sheet, $range, Border::BORDER_MEDIUM, self::COLOR_BORDER_DARK);
		$sheet->getRowDimension($row)->setRowHeight(26); // Refined footer height
		return $row + 1;
	}

	// ── Image ────────────────────────────────────────────────────────────────

	public function addImage($coords, $image_path, $image_name = '', $image_description = '', $height = 80, $offsetX = 10, $offsetY = 8)
	{
		$sheet   = $this->workbook->getActiveSheet();
		$drawing = new Drawing();
		$drawing->setName($image_name);
		$drawing->setDescription($image_description);
		$drawing->setPath($image_path);
		$drawing->setResizeProportional(true);
		$drawing->setHeight($height);
		$drawing->setCoordinates($coords);
		$drawing->setOffsetX($offsetX);
		$drawing->setOffsetY($offsetY);
		$drawing->setWorksheet($sheet);
	}

	// ── Légende ──────────────────────────────────────────────────────────────

	/**
	 * Écrit la légende d'un organe juste sous son tableau : les codes saisis sur
	 * la page de configuration de l'organe, en petit corps de texte.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
	 * @param int   $row
	 * @param int   $nb_data_cols
	 * @param array $section  Section de report_data (clés 'label' et 'legend')
	 * @return int  Next row
	 */
	public function writeLegend($sheet, $row, $nb_data_cols, $section)
	{
		global $langs;

		if (empty($section['legend'])) return $row;

		$last = $this->col(max($nb_data_cols - 1, 1));

		$row++; // aération après le tableau

		$sheet->setCellValue('A'.$row, mb_strtoupper($langs->transnoentities('gp_advexp_legend').' : '.$section['label']));
		$sheet->getStyle('A'.$row)->getFont()->setBold(true)->setSize(11);
		$this->applyFontColor($sheet, 'A'.$row, self::COLOR_INFO_LABEL);
		$sheet->getStyle('A'.$row.':'.$last.$row)->getBorders()->getBottom()
			->setBorderStyle(Border::BORDER_THIN)
			->getColor()->setARGB(self::COLOR_BORDER_DARK);
		$sheet->getRowDimension($row)->setRowHeight(20);
		$row++;

		// Codes in A, or in A:B when the longest one does not fit in A
		// (9 pt bold, ~0.9 width unit per character, plus the indent)
		$code_len = 0;
		foreach ($section['legend'] as $entry) $code_len = max($code_len, mb_strlen($entry['code']));
		$wide_codes = ($nb_data_cols > 2 && $code_len * 0.9 + 2 > $this->colWidth($sheet, 'A'));
		$label_col = $wide_codes ? 'C' : 'B';
		$label_cpl = max(20, $this->rangeWidth($sheet, $label_col, $last) * 1.1);

		foreach ($section['legend'] as $entry) {
			// Code à gauche, signification fusionnée sur le reste
			if ($entry['code'] !== '') {
				if ($wide_codes) $sheet->mergeCells('A'.$row.':B'.$row);
				$sheet->setCellValueExplicit('A'.$row, $entry['code'], DataType::TYPE_STRING);
				$sheet->getStyle('A'.$row)->getFont()->setBold(true)->setSize(9);
				$this->applyFontColor($sheet, 'A'.$row, self::COLOR_INFO_LABEL);
				$sheet->getStyle('A'.$row)->getAlignment()->setIndent(1);
			}

			$label_range = $label_col.$row.':'.$last.$row;
			if ($label_col !== $last) $sheet->mergeCells($label_range);
			$sheet->setCellValueExplicit($label_col.$row, $entry['label'], DataType::TYPE_STRING);
			$sheet->getStyle($label_col.$row)->getFont()->setSize(9);
			$this->applyFontColor($sheet, $label_col.$row, self::COLOR_INFO_VALUE);
			$sheet->getStyle($label_col.$row)->getAlignment()
				->setHorizontal(Alignment::HORIZONTAL_LEFT)
				->setVertical(Alignment::VERTICAL_CENTER)
				->setWrapText(true);

			$sheet->getRowDimension($row)->setRowHeight(max(15, $this->countLines($entry['label'], $label_cpl) * 14));
			$row++;
		}

		return $row;
	}

	// ── Annexe photographique ────────────────────────────────────────────────

	/** Vignettes par ligne dans la feuille PHOTOS */
	const PHOTO_COLS      = 3;
	/** Hauteur d'une vignette (px) et de sa ligne de légende */
	const PHOTO_HEIGHT_PX = 200;

	/**
	 * Écrit une feuille "PHOTOS" : les clichés de la campagne, groupés par organe,
	 * en grille de PHOTO_COLS vignettes légendées par le n° de l'élément.
	 *
	 * @param array $sections  Sections de report_data (clé 'photos' par section)
	 * @param Translate $langs
	 * @return bool  true si la feuille a été créée
	 */
	public function writePhotoSheet($sections, $langs)
	{
		// Regroupe les clichés réellement présents sur le disque
		$groups = array();
		foreach ($sections as $section) {
			if (empty($section['photos'])) continue;
			$files = array();
			foreach ($section['photos'] as $photo) {
				$abs = GestionParcPhoto::getAbsolutePath($photo['path']);
				if (!file_exists($abs)) continue;
				$files[] = array('file' => $abs, 'item' => $photo['item']);
			}
			if (!empty($files)) $groups[] = array('label' => $section['label'], 'files' => $files);
		}
		if (empty($groups)) return false;

		$this->workbook->createSheet();
		$this->workbook->setActiveSheetIndex($this->workbook->getSheetCount() - 1);
		$sheet = $this->workbook->getActiveSheet();
		$sheet->setTitle(mb_strtoupper(mb_substr($langs->transnoentities('gp_advexp_photoannex'), 0, 31)));

		$last_col = $this->col(self::PHOTO_COLS - 1);
		for ($i = 0; $i < self::PHOTO_COLS; $i++) {
			$sheet->getColumnDimension($this->col($i))->setWidth(self::TABLE_WIDTH / self::PHOTO_COLS);
		}
		$this->applyPrintSetup($sheet);

		$row = 1;

		// Titre de l'annexe
		$range = 'A'.$row.':'.$last_col.$row;
		$sheet->mergeCells($range);
		$sheet->setCellValue('A'.$row, mb_strtoupper($langs->transnoentities('gp_advexp_photoannex')));
		$this->applyFill($sheet, $range, self::COLOR_TITLE_BG);
		$this->applyFontColor($sheet, $range, self::COLOR_TITLE_FG);
		$sheet->getStyle($range)->getFont()->setBold(true)->setSize(18);
		$sheet->getStyle($range)->getAlignment()
			->setHorizontal(Alignment::HORIZONTAL_CENTER)
			->setVertical(Alignment::VERTICAL_CENTER);
		$sheet->getRowDimension($row)->setRowHeight(40);
		$row += 2;

		foreach ($groups as $group) {
			$row = $this->writeSectionTitle($sheet, $row, self::PHOTO_COLS, $group['label']);

			$col = 0;
			foreach ($group['files'] as $photo) {
				if ($col === 0) {
					// Ligne des images puis ligne des légendes
					$sheet->getRowDimension($row)->setRowHeight(self::PHOTO_HEIGHT_PX * 0.78);
					$sheet->getRowDimension($row + 1)->setRowHeight(20);
				}

				$cell = $this->col($col).$row;
				$this->addImage($cell, $photo['file'], basename($photo['file']), $photo['item'], self::PHOTO_HEIGHT_PX, 8, 6);

				$cap = $this->col($col).($row + 1);
				$sheet->setCellValue($cap, $photo['item']);
				$sheet->getStyle($cap)->getFont()->setSize(11);
				$this->applyFontColor($sheet, $cap, self::COLOR_INFO_VALUE);
				$sheet->getStyle($cap)->getAlignment()
					->setHorizontal(Alignment::HORIZONTAL_CENTER)
					->setVertical(Alignment::VERTICAL_CENTER);

				$col++;
				if ($col >= self::PHOTO_COLS) {
					$col = 0;
					$row += 2;
				}
			}

			if ($col > 0) $row += 2;
			$row++;
		}

		return true;
	}
}
