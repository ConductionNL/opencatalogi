<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. -->

# Scan fixtures

`scanned-letter.pdf`: a one-page letter as a scanner delivers it. It is an A4 page at 150 dpi, one grayscale JPEG image and no text layer (`pdftotext` gives nothing). The letter holds made-up names: the addressee "Jan de Vries" (also "heer De Vries" in the salutation) and the signer "Petra Jansen". Tesseract 5.3.4 (`nld`) reads it at about 95% confidence.

How it was made: ImageMagick rendered the letter text onto a white page, tilted it 0.6 degrees, added light noise and blur, and scaled it to 150 dpi. Ghostscript (`pdfwrite`, JPEG passed through) then wrote it as a PDF, because OpenRegister's PDF image burner (SAPP) cannot load the PDF ImageMagick writes directly.
