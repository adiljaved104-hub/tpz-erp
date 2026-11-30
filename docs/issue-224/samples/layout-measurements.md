# Issue #224 — A4 sample measurements

These measurements were taken from the five generated, non-issued review PDFs in this folder.

## Page size and pagination

All pages are A4 portrait: **595.28 × 841.89 pt** (210 × 297 mm).

| Sample | Pages |
| --- | ---: |
| `paid_with_stamp.pdf` | 1 |
| `paid_without_stamp.pdf` | 1 |
| `unpaid_with_stamp.pdf` | 1 |
| `unpaid_without_stamp.pdf` | 1 |
| `multiple_products.pdf` | 2 |

## Measured ink margins

Rasterized with Poppler at 96 dpi (794 × 1123 px); the ink bounds count pixels where any RGB channel is below 242. Pixel bounds were converted using the A4 physical dimensions.

| Representative page | Left | Right | Top | Bottom |
| --- | ---: | ---: | ---: | ---: |
| Single-page paid sample with stamp | 5.6 mm | 5.6 mm | 6.9 mm | 6.3 mm |
| Multi-product sample, page 2 | 5.6 mm | 5.6 mm | 5.6 mm | 8.2 mm |

The long horizontal rules in the PDF content streams span x=15.591 pt to x=579.689 pt on a 595.28 pt page, or **5.5 mm from each page edge**. This confirms the practical content width is about **199 mm**.

## Font sizes embedded in PDF text operators

Measured from decoded PDF page content streams. Dompdf stores the terms size as 9.8 pt after rounding the 9.75 pt stylesheet value.

| Element | Measured size |
| --- | ---: |
| “TAX INVOICE” heading | 28 pt |
| General body text | 10.5 pt |
| Product descriptions | 11 pt |
| Terms & Conditions | 9.8 pt |
| Invoice total amount | 15 pt |
| Other embedded sizes used by bilingual labels and footer branding | 6–20 pt |

The five PDFs are synthetic review samples; each is visibly marked **SAMPLE — NOT ISSUED** and uses no real customer or product records.


## Revision notice
The committed PDF samples and measurements above are the original draft evidence (5209c5f1), not the revised candidate. Regenerate and inspect current PDF artifacts from the focused invoice workflow before Owner design approval. No golden logo is invented or substituted.
