<?php

namespace App\Services\DocumentStudio;

use App\Models\DocumentAsset;
use App\Models\DocumentTemplate;
use App\Models\TrainingProgram;
use Illuminate\Http\UploadedFile;

class OfficialBlueprintBuilder
{
    public const COTC_PRESET = 'official_mcare_cotc_v1';

    public const TOR_PRESET = 'official_mcare_tor_v1';

    public const SOA_PRESET = 'official_mcare_soa_v1';

    public function __construct(
        private readonly AssetSecurityService $assetSecurity,
    ) {}

    /**
     * Build the authentic original MCARE COTC layout (US Letter Landscape, 279.4 x 215.9 mm)
     * as 100% native editable PDFme schemas on the clean purple swirled border PDF.
     */
    public function buildCotcState(DocumentTemplate $template, ?TrainingProgram $program = null): array
    {
        $mcareLogo = $this->seedImageAsset($template, public_path('assets/official-logo.png'), 'official-logo.png', DocumentAsset::TYPE_LOGO);
        $tesdaLogo = $this->seedImageAsset($template, public_path('assets/tesda-accredited-logo.png'), 'tesda-accredited-logo.png', DocumentAsset::TYPE_IMAGE);

        $programName = $program?->name ?: 'Caregiving NC II';
        $isCaregivingNcIi = str_contains(mb_strtoupper($programName), 'NC II') || $program === null;
        $competenciesContent = $isCaregivingNcIi
            ? PlaceholderRegistry::caregivingNcIiCompetenciesText()
            : '{{competencies_list}}';

        $schemas = [
            // Left Primary Certificate Column (x: 14..192.5 mm, center: 103.25 mm)
            [
                'name' => 'cotc_title_line_1',
                'type' => 'text',
                'position' => ['x' => 14.0, 'y' => 24.0],
                'width' => 178.5,
                'height' => 21.0,
                'fontSize' => 42,
                'fontName' => 'UnifrakturMaguntia',
                'fontColor' => '#050505',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'Certificate of Training',
            ],
            [
                'name' => 'cotc_title_line_2',
                'type' => 'text',
                'position' => ['x' => 14.0, 'y' => 49.0],
                'width' => 178.5,
                'height' => 20.0,
                'fontSize' => 42,
                'fontName' => 'UnifrakturMaguntia',
                'fontColor' => '#050505',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'Completion',
            ],
            [
                'name' => 'salutation',
                'type' => 'text',
                'position' => ['x' => 14.0, 'y' => 72.0],
                'width' => 178.5,
                'height' => 12.0,
                'fontSize' => 22,
                'fontName' => 'PinyonScript',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'This Certifies that',
            ],
            [
                'name' => 'trainee_name',
                'type' => 'text',
                'position' => ['x' => 14.0, 'y' => 90.0],
                'width' => 178.5,
                'height' => 15.0,
                'fontSize' => 24,
                'fontName' => 'LibreBaskerville-Bold',
                'fontColor' => '#050505',
                'alignment' => 'center',
                'verticalAlignment' => 'bottom',
                'dynamicFontSize' => ['min' => 13, 'max' => 24, 'fit' => 'horizontal'],
                'binding' => '{{trainee_name}}',
                'content' => '{{trainee_name}}',
            ],
            [
                'name' => 'name_divider_line',
                'type' => 'line',
                'position' => ['x' => 14.0, 'y' => 106.5],
                'width' => 178.5,
                'height' => 0.45,
                'color' => '#cf62ea',
                'readOnly' => true,
            ],
            [
                'name' => 'completion_statement',
                'type' => 'text',
                'position' => ['x' => 14.0, 'y' => 110.5],
                'width' => 178.5,
                'height' => 10.5,
                'fontSize' => 19,
                'fontName' => 'PinyonScript',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'has successfully completed the course of study required for',
            ],
            [
                'name' => 'training_program',
                'type' => 'text',
                'position' => ['x' => 14.0, 'y' => 122.0],
                'width' => 178.5,
                'height' => 12.5,
                'fontSize' => 24,
                'fontName' => 'PinyonScript',
                'fontColor' => '#050505',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'dynamicFontSize' => ['min' => 16, 'max' => 24, 'fit' => 'horizontal'],
                'binding' => '{{training_program}}',
                'content' => '{{training_program}}',
            ],
            [
                'name' => 'completion_line',
                'type' => 'text',
                'position' => ['x' => 14.0, 'y' => 139.0],
                'width' => 178.5,
                'height' => 9.0,
                'fontSize' => 11.5,
                'fontName' => 'LibreBaskerville',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'dynamicFontSize' => ['min' => 8.5, 'max' => 11.5, 'fit' => 'horizontal'],
                'binding' => '{{completion_line}}',
                'content' => '{{completion_line}}',
            ],
            [
                'name' => 'trainer_name',
                'type' => 'text',
                'position' => ['x' => 76.0, 'y' => 176.5],
                'width' => 58.0,
                'height' => 6.0,
                'fontSize' => 10,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#050505',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'binding' => '{{trainer_name}}',
                'content' => '{{trainer_name}}',
            ],
            [
                'name' => 'trainer_role',
                'type' => 'text',
                'position' => ['x' => 76.0, 'y' => 183.0],
                'width' => 58.0,
                'height' => 5.0,
                'fontSize' => 8.5,
                'fontName' => 'Montserrat',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'TVI Trainer',
            ],
            [
                'name' => 'registrar_name',
                'type' => 'text',
                'position' => ['x' => 136.0, 'y' => 176.5],
                'width' => 58.0,
                'height' => 6.0,
                'fontSize' => 10,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#050505',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'binding' => '{{registrar_name}}',
                'content' => '{{registrar_name}}',
            ],
            [
                'name' => 'registrar_role',
                'type' => 'text',
                'position' => ['x' => 136.0, 'y' => 183.0],
                'width' => 58.0,
                'height' => 5.0,
                'fontSize' => 8.5,
                'fontName' => 'Montserrat',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'TVI Registrar',
            ],
        ];

        // Right Institutional Logo Header & Units of Competencies Sidebar (x: 198..268 mm)
        if ($mcareLogo) {
            $schemas[] = [
                'name' => 'mcare_logo',
                'type' => 'image',
                'position' => ['x' => 201.0, 'y' => 12.0],
                'width' => 24.5,
                'height' => 24.5,
                'asset_id' => $mcareLogo->id,
                'content' => route('admin.document-studio.assets.stream', $mcareLogo->id, false),
            ];
        }

        if ($tesdaLogo) {
            $schemas[] = [
                'name' => 'tesda_logo',
                'type' => 'image',
                'position' => ['x' => 231.0, 'y' => 15.0],
                'width' => 33.5,
                'height' => 18.0,
                'asset_id' => $tesdaLogo->id,
                'content' => route('admin.document-studio.assets.stream', $tesdaLogo->id, false),
            ];
        }

        array_push(
            $schemas,
            [
                'name' => 'competencies_heading',
                'type' => 'text',
                'position' => ['x' => 197.5, 'y' => 39.5],
                'width' => 71.0,
                'height' => 5.0,
                'fontSize' => 7.5,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#050505',
                'alignment' => 'left',
                'verticalAlignment' => 'middle',
                'content' => 'UNITS OF COMPETENCIES',
            ],
            [
                'name' => 'competencies_body',
                'type' => 'text',
                'position' => ['x' => 197.5, 'y' => 45.5],
                'width' => 71.0,
                'height' => 154.0,
                'fontSize' => 6.4,
                'lineHeight' => 1.28,
                'fontName' => 'Montserrat',
                'fontColor' => '#111111',
                'alignment' => 'left',
                'verticalAlignment' => 'top',
                'content' => $competenciesContent,
            ],
            [
                'name' => 'certificate_number',
                'type' => 'text',
                'position' => ['x' => 188.0, 'y' => 201.5],
                'width' => 80.5,
                'height' => 4.5,
                'fontSize' => 5.8,
                'fontName' => 'Montserrat',
                'fontColor' => '#475569',
                'alignment' => 'right',
                'verticalAlignment' => 'middle',
                'binding' => 'Enrollment ID: {{enrollment_number}} | {{certificate_number}} | Version {{document_version}}',
                'content' => 'Enrollment ID: {{enrollment_number}} | {{certificate_number}} | Version {{document_version}}',
            ],
        );

        return [
            'schema_version' => '1.0',
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'blueprint_preset' => self::COTC_PRESET,
            'page' => [
                'size' => 'letter',
                'orientation' => 'landscape',
                'width_mm' => 279.4,
                'height_mm' => 215.9,
            ],
            'base_pdf_url' => '/assets/cotc-base-template.pdf',
            'schemas' => [$schemas],
        ];
    }

    /**
     * Build the authentic original MCARE TOR layout (A4 Portrait, 210 x 297 mm)
     * matching FpdfOfficialDocumentRenderer::renderTor() and tor.blade.php in native PDFme.
     */
    public function buildTorState(DocumentTemplate $template, ?TrainingProgram $program = null): array
    {
        $mcareLogo = $this->seedImageAsset($template, public_path('assets/official-logo.png'), 'official-logo.png', DocumentAsset::TYPE_LOGO);

        $sampleRows = array_map(
            fn (array $row): array => [$row['code'], $row['title'], $row['grade'], $row['status']],
            PlaceholderRegistry::samplePayload('tor')['tor_competencies'] ?? [],
        );

        $schemas = [];

        // 1. Header Band (y: 7..38 mm)
        if ($mcareLogo) {
            $schemas[] = [
                'name' => 'mcare_logo',
                'type' => 'image',
                'position' => ['x' => 30.0, 'y' => 7.0],
                'width' => 20.0,
                'height' => 20.0,
                'asset_id' => $mcareLogo->id,
                'content' => route('admin.document-studio.assets.stream', $mcareLogo->id, false),
            ];
        }

        array_push(
            $schemas,
            [
                'name' => 'organization_name',
                'type' => 'text',
                'position' => ['x' => 55.0, 'y' => 7.0],
                'width' => 125.0,
                'height' => 8.5,
                'fontSize' => 18,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#080808',
                'alignment' => 'center',
                'verticalAlignment' => 'top',
                'dynamicFontSize' => ['min' => 12, 'max' => 18, 'fit' => 'horizontal'],
                'binding' => '{{organization_name}}',
                'content' => '{{organization_name}}',
            ],
            [
                'name' => 'organization_contact',
                'type' => 'text',
                'position' => ['x' => 55.0, 'y' => 15.8],
                'width' => 125.0,
                'height' => 8.0,
                'fontSize' => 7,
                'lineHeight' => 1.3,
                'fontName' => 'Montserrat',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'top',
                'content' => "{{organization_address}}\n{{organization_phone}}",
            ],
            [
                'name' => 'registrar_heading',
                'type' => 'text',
                'position' => ['x' => 55.0, 'y' => 24.5],
                'width' => 125.0,
                'height' => 6.5,
                'fontSize' => 13,
                'fontName' => 'LibreBaskerville-Bold',
                'fontColor' => '#080808',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'REGISTRAR',
            ],
            [
                'name' => 'purple_rule',
                'type' => 'rectangle',
                'position' => ['x' => 12.0, 'y' => 36.5],
                'width' => 186.0,
                'height' => 1.2,
                'color' => '#9c7ac3',
                'borderColor' => '#9c7ac3',
                'borderWidth' => 0,
                'readOnly' => true,
            ],

            // 2. Document Title & Student Header (y: 40..74.5 mm)
            [
                'name' => 'tor_title',
                'type' => 'text',
                'position' => ['x' => 8.0, 'y' => 40.5],
                'width' => 194.0,
                'height' => 7.5,
                'fontSize' => 13.5,
                'fontName' => 'LibreBaskerville-Bold',
                'fontColor' => '#080808',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'binding' => '{{tor_title}}',
                'content' => '{{tor_title}}',
            ],
            [
                'name' => 'trainee_name',
                'type' => 'text',
                'position' => ['x' => 8.0, 'y' => 49.0],
                'width' => 194.0,
                'height' => 8.5,
                'fontSize' => 15.5,
                'fontName' => 'LibreBaskerville-Bold',
                'fontColor' => '#080808',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'dynamicFontSize' => ['min' => 10, 'max' => 15.5, 'fit' => 'horizontal'],
                'binding' => '"{{trainee_name}}"',
                'content' => '"{{trainee_name}}"',
            ],
            [
                'name' => 'training_program_banner',
                'type' => 'text',
                'position' => ['x' => 8.0, 'y' => 58.2],
                'width' => 194.0,
                'height' => 6.5,
                'fontSize' => 12,
                'fontName' => 'LibreBaskerville-Bold',
                'fontColor' => '#080808',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'binding' => '{{training_program}}',
                'content' => '{{training_program}}',
            ],
            [
                'name' => 'course_hours_banner',
                'type' => 'text',
                'position' => ['x' => 8.0, 'y' => 64.8],
                'width' => 194.0,
                'height' => 9.5,
                'fontSize' => 9.5,
                'lineHeight' => 1.2,
                'fontName' => 'PlayfairDisplay-Italic',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'top',
                'content' => "Course\n({{course_hours}} Hours)",
            ],

            // 3. Left Academic Details Sidebar (#c9c9f8 periwinkle boxes, x: 8, w: 52, y: 76..228 mm)
            $this->torBox('box_entrance', 8.0, 76.0, 52.0, 17.0, '#c9c9f8'),
            $this->torLabel('lbl_entrance', 9.2, 77.2, 49.6, 4.0, 'Entrance Date:'),
            $this->torValue('val_entrance', 9.2, 81.5, 49.6, 10.5, '{{entrance_date}}', 7.0),

            $this->torBox('box_address', 8.0, 93.0, 52.0, 17.0, '#c9c9f8'),
            $this->torLabel('lbl_address', 9.2, 94.2, 49.6, 4.0, 'Address:'),
            $this->torValue('val_address', 9.2, 98.5, 49.6, 10.8, '{{trainee_address}}', 6.4),

            $this->torBox('box_school', 8.0, 110.0, 52.0, 16.0, '#c9c9f8'),
            $this->torLabel('lbl_school', 9.2, 111.0, 49.6, 3.8, 'Last School Attended:'),
            $this->torValue('val_school', 9.2, 114.6, 49.6, 4.2, '{{last_school}}', 6.4),
            $this->torLabel('lbl_category', 9.2, 118.8, 49.6, 3.6, 'Category:'),
            $this->torValue('val_category', 9.2, 122.2, 49.6, 3.5, '{{education_category}}', 6.4),

            $this->torBox('box_course', 8.0, 126.0, 52.0, 19.0, '#c9c9f8'),
            $this->torLabel('lbl_course', 9.2, 127.0, 49.6, 3.8, 'TITLE/COURSE:'),
            $this->torValue('val_course', 9.2, 130.8, 49.6, 4.8, '{{training_program}}', 6.6),
            [
                'name' => 'lbl_graduated',
                'type' => 'text',
                'position' => ['x' => 9.2, 'y' => 136.0],
                'width' => 49.6,
                'height' => 3.8,
                'fontSize' => 6.6,
                'fontName' => 'PlayfairDisplay-Italic',
                'fontColor' => '#111111',
                'alignment' => 'left',
                'verticalAlignment' => 'top',
                'content' => 'Date Completed/Graduated:',
            ],
            $this->torValue('val_graduated', 9.2, 140.0, 49.6, 4.5, '{{completion_date}}', 6.6),

            $this->torBox('box_marks', 8.0, 145.0, 52.0, 65.0, '#c9c9f8'),
            $this->torLabel('lbl_marks', 9.2, 146.2, 49.6, 4.0, 'Official Marks:'),
            $this->torValue('val_marks_left', 9.2, 150.6, 23.5, 45.0, implode("\n", [
                '1.00 - 99%', '1.10 - 98%', '1.20 - 97%', '1.25 - 96%', '1.30 - 95%',
                '1.40 - 94%', '1.50 - 93%', '1.60 - 92%', '1.70 - 91%', '1.75 - 90%',
                '1.80 - 89%', '1.90 - 88%',
            ]), 6.0, 1.38),
            $this->torValue('val_marks_right', 33.8, 150.6, 25.0, 47.0, implode("\n", [
                '2.00 - 87%', '2.10 - 86%', '2.20 - 85%', '2.25 - 84%', '2.30 - 83%',
                '2.40 - 82%', '2.50 - 81%', '2.60 - 80%', '2.70 - 79%', '2.75 - 78%',
                '2.80 - 77%', '2.90 - 76%', '3.00 - 75%',
            ]), 6.0, 1.38),
            $this->torValue('val_marks_legend', 9.2, 200.5, 49.6, 8.5, "1.00-3.00 Competent\n4.00-5.00 Not Yet Competent", 6.1, 1.3),

            $this->torBox('box_remarks', 8.0, 210.0, 52.0, 18.0, '#c9c9f8'),
            $this->torLabel('lbl_remarks', 9.2, 211.2, 49.6, 4.0, 'Remarks:'),
            [
                'name' => 'val_remarks',
                'type' => 'text',
                'position' => ['x' => 9.2, 'y' => 216.2],
                'width' => 49.6,
                'height' => 11.0,
                'fontSize' => 7.2,
                'lineHeight' => 1.3,
                'fontName' => 'PlayfairDisplay-Italic',
                'fontColor' => '#111111',
                'alignment' => 'left',
                'verticalAlignment' => 'top',
                'content' => 'For Records and Reference Purposes',
            ],

            // 4. Right Competency & Grades Matrix (#facbfa soft pink backdrop + 4-column PDFme table)
            $this->torBox('box_grades_backdrop', 60.0, 76.0, 142.0, 152.0, '#facbfa'),
            [
                'name' => 'tor_competencies',
                'type' => 'table',
                'binding' => '{{tor_competencies}}',
                'position' => ['x' => 60.0, 'y' => 76.0],
                'width' => 142.0,
                'height' => 132.0,
                'showHead' => true,
                'repeatHead' => false,
                'head' => ['Course Code', 'Course Title', 'Final Grade', 'Remarks'],
                'headWidthPercentages' => [15.5, 49.3, 15.5, 19.7],
                'content' => json_encode($sampleRows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'tableStyles' => [
                    'borderColor' => '#111111',
                    'borderWidth' => 0.35,
                ],
                'headStyles' => [
                    'fontName' => 'Montserrat-Bold',
                    'fontSize' => 7.5,
                    'lineHeight' => 1.15,
                    'alignment' => 'center',
                    'verticalAlignment' => 'middle',
                    'fontColor' => '#111111',
                    'backgroundColor' => '#facbfa',
                    'borderColor' => '#111111',
                    'borderWidth' => ['top' => 0.35, 'right' => 0.35, 'bottom' => 0.35, 'left' => 0.35],
                    'padding' => ['top' => 2.4, 'right' => 1.2, 'bottom' => 2.4, 'left' => 1.2],
                ],
                'bodyStyles' => [
                    'fontName' => 'Montserrat',
                    'fontSize' => 7.0,
                    'lineHeight' => 1.18,
                    'alignment' => 'left',
                    'verticalAlignment' => 'middle',
                    'fontColor' => '#111111',
                    'backgroundColor' => '#facbfa',
                    'alternateBackgroundColor' => '#facbfa',
                    'borderColor' => '#111111',
                    'borderWidth' => ['top' => 0.35, 'right' => 0.35, 'bottom' => 0.35, 'left' => 0.35],
                    'padding' => ['top' => 1.5, 'right' => 1.2, 'bottom' => 1.5, 'left' => 1.4],
                ],
                'columnStyles' => [
                    'alignment' => [
                        '0' => 'center',
                        '1' => 'left',
                        '2' => 'center',
                        '3' => 'center',
                    ],
                ],
            ],
            [
                'name' => 'nothing_follows',
                'type' => 'text',
                'position' => ['x' => 60.0, 'y' => 214.0],
                'width' => 142.0,
                'height' => 8.0,
                'fontSize' => 7.8,
                'characterSpacing' => 0.6,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => '* * * * * NOTHING FOLLOWS * * * * *',
            ],

            // 5. Bottom 3-Column Approval & Seal Row (y: 228..260 mm, h: 32 mm)
            $this->torBox('box_prepared_by', 8.0, 228.0, 52.0, 32.0, '#c9c9f8'),
            [
                'name' => 'lbl_prepared_by',
                'type' => 'text',
                'position' => ['x' => 10.0, 'y' => 230.0],
                'width' => 48.0,
                'height' => 5.0,
                'fontSize' => 6.8,
                'fontName' => 'Montserrat',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'top',
                'content' => 'Prepared by:',
            ],
            [
                'name' => 'trainer_name',
                'type' => 'text',
                'position' => ['x' => 10.0, 'y' => 247.5],
                'width' => 48.0,
                'height' => 5.5,
                'fontSize' => 7.4,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#080808',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'binding' => '{{trainer_name}}',
                'content' => '{{trainer_name}}',
            ],
            [
                'name' => 'trainer_role',
                'type' => 'text',
                'position' => ['x' => 10.0, 'y' => 253.5],
                'width' => 48.0,
                'height' => 4.8,
                'fontSize' => 6.4,
                'fontName' => 'Montserrat',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'binding' => '{{trainer_role}}',
                'content' => '{{trainer_role}}',
            ],

            $this->torBox('box_certified_by', 60.0, 228.0, 71.0, 32.0, '#facbfa'),
            [
                'name' => 'lbl_certified_by',
                'type' => 'text',
                'position' => ['x' => 62.0, 'y' => 230.0],
                'width' => 67.0,
                'height' => 5.0,
                'fontSize' => 6.8,
                'fontName' => 'Montserrat',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'top',
                'content' => 'Certified by:',
            ],
            [
                'name' => 'registrar_name',
                'type' => 'text',
                'position' => ['x' => 62.0, 'y' => 247.5],
                'width' => 67.0,
                'height' => 5.5,
                'fontSize' => 7.4,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#080808',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'binding' => '{{registrar_name}}',
                'content' => '{{registrar_name}}',
            ],
            [
                'name' => 'registrar_role',
                'type' => 'text',
                'position' => ['x' => 62.0, 'y' => 253.5],
                'width' => 67.0,
                'height' => 4.8,
                'fontSize' => 6.4,
                'fontName' => 'Montserrat',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'binding' => '{{registrar_role}}',
                'content' => '{{registrar_role}}',
            ],

            $this->torBox('box_seal', 131.0, 228.0, 71.0, 32.0, '#facbfa'),
            [
                'name' => 'lbl_seal',
                'type' => 'text',
                'position' => ['x' => 133.0, 'y' => 230.0],
                'width' => 67.0,
                'height' => 5.0,
                'fontSize' => 6.8,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'top',
                'content' => 'Seal',
            ],
            [
                'name' => 'lbl_seal_note',
                'type' => 'text',
                'position' => ['x' => 133.0, 'y' => 253.5],
                'width' => 67.0,
                'height' => 4.8,
                'fontSize' => 6.3,
                'fontName' => 'PlayfairDisplay-Italic',
                'fontColor' => '#111111',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'Not valid without official seal',
            ],

            // 6. Document Verification Footer
            [
                'name' => 'certificate_number',
                'type' => 'text',
                'position' => ['x' => 8.0, 'y' => 262.5],
                'width' => 194.0,
                'height' => 5.0,
                'fontSize' => 5.8,
                'fontName' => 'Montserrat',
                'fontColor' => '#64748b',
                'alignment' => 'right',
                'verticalAlignment' => 'middle',
                'binding' => 'Document no. {{certificate_number}} | Version {{document_version}}',
                'content' => 'Document no. {{certificate_number}} | Version {{document_version}}',
            ],
        );

        return [
            'schema_version' => '1.0',
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'blueprint_preset' => self::TOR_PRESET,
            'page' => [
                'size' => 'a4',
                'orientation' => 'portrait',
                'width_mm' => 210.0,
                'height_mm' => 297.0,
            ],
            'base_pdf_url' => '/assets/tor-base-template.pdf',
            'schemas' => [$schemas],
        ];
    }

    /**
     * Build the authentic official MCARE Statement of Account layout (US Letter Portrait, 215.9 x 279.4 mm)
     * as 100% native editable PDFme schemas matching StatementOfAccountPdfService millimeter-for-millimeter.
     */
    public function buildSoaState(
        DocumentTemplate $template,
        ?TrainingProgram $program = null,
        ?bool $includeTraineeId = null,
        ?bool $includeSignatories = null,
    ): array {
        $siteSettings = \Illuminate\Support\Facades\Schema::hasTable('public_site_settings')
            ? \App\Models\PublicSiteSetting::current()
            : new \App\Models\PublicSiteSetting(\App\Models\PublicSiteSetting::defaultAttributes());

        $showTraineeId = $includeTraineeId ?? $siteSettings->soaShowTraineeId();
        $showSignatories = $includeSignatories ?? $siteSettings->soaShowSignatories();

        $mcareLogoPath = is_file(public_path('assets/mcare-soa-logo.png'))
            ? public_path('assets/mcare-soa-logo.png')
            : public_path('assets/images/logoicon.png');
        $mcareLogo = $this->seedImageAsset($template, $mcareLogoPath, 'mcare-soa-logo.png', DocumentAsset::TYPE_LOGO);
        $tesdaLogo = $this->seedImageAsset($template, public_path('assets/tesda-logo.png'), 'tesda-logo.png', DocumentAsset::TYPE_IMAGE);

        $schemas = [];

        // 1. Institutional Header with MCARE (Left) & Official TESDA Seal (Right)
        if ($mcareLogo) {
            $schemas[] = [
                'name' => 'soa_mcare_logo',
                'type' => 'image',
                'position' => ['x' => 16.0, 'y' => 12.0],
                'width' => 27.5,
                'height' => 26.6,
                'asset_id' => $mcareLogo->id,
                'content' => route('admin.document-studio.assets.stream', $mcareLogo->id, false),
            ];
        }

        if ($tesdaLogo) {
            $schemas[] = [
                'name' => 'soa_tesda_logo',
                'type' => 'image',
                'position' => ['x' => 173.4, 'y' => 12.0],
                'width' => 26.5,
                'height' => 26.5,
                'asset_id' => $tesdaLogo->id,
                'content' => route('admin.document-studio.assets.stream', $tesdaLogo->id, false),
            ];
        }

        array_push(
            $schemas,
            [
                'name' => 'soa_header_mission',
                'type' => 'text',
                'position' => ['x' => 45.0, 'y' => 17.0],
                'width' => 56.0,
                'height' => 7.5,
                'fontSize' => 13.5,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#4b1b5f',
                'alignment' => 'right',
                'verticalAlignment' => 'middle',
                'content' => 'MISSION CARE',
            ],
            [
                'name' => 'soa_header_center',
                'type' => 'text',
                'position' => ['x' => 102.5, 'y' => 17.0],
                'width' => 69.0,
                'height' => 7.5,
                'fontSize' => 13.5,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#d81b60',
                'alignment' => 'left',
                'verticalAlignment' => 'middle',
                'content' => 'TRAINING CENTER',
            ],
            [
                'name' => 'soa_header_address',
                'type' => 'text',
                'position' => ['x' => 43.5, 'y' => 26.5],
                'width' => 129.9,
                'height' => 5.0,
                'fontSize' => 9.0,
                'fontName' => 'Montserrat',
                'fontColor' => '#373737',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'Zone 3, San Isidro Pob, Pili, Camarines Sur',
            ],

            // 2. Document Title
            [
                'name' => 'soa_document_title',
                'type' => 'text',
                'position' => ['x' => 16.0, 'y' => 42.5],
                'width' => 183.9,
                'height' => 6.5,
                'fontSize' => 11.5,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#282828',
                'alignment' => 'center',
                'verticalAlignment' => 'middle',
                'content' => 'S T A T E M E N T   O F   A C C O U N T',
            ],

            // 3. Trainee & Enrollment Information Table (3 rows x 4 columns)
            [
                'name' => 'soa_section_info',
                'type' => 'text',
                'position' => ['x' => 16.0, 'y' => 51.0],
                'width' => 183.9,
                'height' => 5.0,
                'fontSize' => 8.5,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#4b1b5f',
                'alignment' => 'left',
                'verticalAlignment' => 'middle',
                'content' => 'TRAINEE & ENROLLMENT INFORMATION',
            ],
            // Row 1 boxes & texts
            $this->soaBox('soa_info_r1_c1_bg', 16.0, 56.0, 34.0, 7.5, '#f6f8fa'),
            $this->soaBox('soa_info_r1_c2_bg', 50.0, 56.0, 66.0, 7.5, '#ffffff'),
            $this->soaBox('soa_info_r1_c3_bg', 116.0, 56.0, 36.0, 7.5, '#f6f8fa'),
            $this->soaBox('soa_info_r1_c4_bg', 152.0, 56.0, 47.9, 7.5, '#ffffff'),
            $this->soaCellText('soa_lbl_full_name', 17.5, 56.0, 31.5, 7.5, 'Full Name:', 8.0, 'Montserrat-Bold', '#505050', 'left'),
            $this->soaCellText('soa_val_trainee_name', 51.5, 56.0, 63.0, 7.5, '{{trainee_name}}', 9.0, 'Montserrat-Bold', '#141414', 'left', '{{trainee_name}}'),
            $this->soaCellText('soa_lbl_statement_date', 117.5, 56.0, 33.5, 7.5, 'Statement Date:', 8.0, 'Montserrat-Bold', '#505050', 'left'),
            $this->soaCellText('soa_val_statement_date', 153.5, 56.0, 45.0, 7.5, '{{statement_date}}', 8.5, 'Montserrat', '#141414', 'left', '{{statement_date}}'),

            // Row 2 boxes & texts (Trainee ID No. when enabled; Enrollment No. when disabled)
            $this->soaBox('soa_info_r2_c1_bg', 16.0, 63.5, 34.0, 7.5, '#f6f8fa'),
            $this->soaBox('soa_info_r2_c2_bg', 50.0, 63.5, 66.0, 7.5, '#ffffff'),
            $this->soaBox('soa_info_r2_c3_bg', 116.0, 63.5, 36.0, 7.5, '#f6f8fa'),
            $this->soaBox('soa_info_r2_c4_bg', 152.0, 63.5, 47.9, 7.5, '#ffffff'),
            $this->soaCellText('soa_lbl_id_number', 17.5, 63.5, 31.5, 7.5, $showTraineeId ? 'Trainee ID No.:' : 'Enrollment No.:', 8.0, 'Montserrat-Bold', '#505050', 'left'),
            $this->soaCellText('soa_val_id_number', 51.5, 63.5, 63.0, 7.5, $showTraineeId ? '{{trainee_id_number}}' : '{{enrollment_number}}', 9.0, 'Montserrat-Bold', '#4b1b5f', 'left', $showTraineeId ? '{{trainee_id_number}}' : '{{enrollment_number}}'),
            $this->soaCellText('soa_lbl_batch', 117.5, 63.5, 33.5, 7.5, 'Batch & Schedule:', 8.0, 'Montserrat-Bold', '#505050', 'left'),
            $this->soaCellText('soa_val_batch', 153.5, 63.5, 45.0, 7.5, '{{batch_schedule}}', 8.5, 'Montserrat-Bold', '#141414', 'left', '{{batch_schedule}}'),

            // Row 3 boxes & texts
            $this->soaBox('soa_info_r3_c1_bg', 16.0, 71.0, 34.0, 7.5, '#f6f8fa'),
            $this->soaBox('soa_info_r3_c2_bg', 50.0, 71.0, 149.9, 7.5, '#ffffff'),
            $this->soaCellText('soa_lbl_qualification', 17.5, 71.0, 31.5, 7.5, 'Qualification:', 8.0, 'Montserrat-Bold', '#505050', 'left'),
            $this->soaCellText('soa_val_qualification', 51.5, 71.0, 146.5, 7.5, '{{training_program}}', 8.5, 'Montserrat-Bold', '#141414', 'left', '{{training_program}}'),

            // 4. Particulars & Assessment Breakdown
            [
                'name' => 'soa_section_particulars',
                'type' => 'text',
                'position' => ['x' => 16.0, 'y' => 82.0],
                'width' => 183.9,
                'height' => 5.0,
                'fontSize' => 8.5,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#4b1b5f',
                'alignment' => 'left',
                'verticalAlignment' => 'middle',
                'content' => 'PARTICULARS & ASSESSMENT BREAKDOWN',
            ],
            $this->soaBox('soa_part_head_c1_bg', 16.0, 87.0, 128.9, 7.5, '#eef2f7'),
            $this->soaBox('soa_part_head_c2_bg', 144.9, 87.0, 55.0, 7.5, '#eef2f7'),
            $this->soaCellText('soa_part_head_desc', 17.5, 87.0, 125.5, 7.5, 'Particulars / Description', 8.5, 'Montserrat-Bold', '#3c3c3c', 'left'),
            $this->soaCellText('soa_part_head_amt', 146.4, 87.0, 51.5, 7.5, 'Amount (PHP)', 8.5, 'Montserrat-Bold', '#3c3c3c', 'right'),

            $this->soaBox('soa_part_r1_c1_bg', 16.0, 94.5, 128.9, 7.5, '#ffffff'),
            $this->soaBox('soa_part_r1_c2_bg', 144.9, 94.5, 55.0, 7.5, '#ffffff'),
            $this->soaCellText('soa_part_r1_desc', 17.5, 94.5, 125.5, 7.5, 'Tuition & Training Assessment Fee', 8.5, 'Montserrat', '#141414', 'left'),
            $this->soaCellText('soa_part_r1_amt', 146.4, 94.5, 51.5, 7.5, '{{gross_program_fee}}', 8.5, 'Montserrat', '#141414', 'right', '{{gross_program_fee}}'),

            $this->soaBox('soa_part_r2_c1_bg', 16.0, 102.0, 128.9, 7.5, '#ffffff'),
            $this->soaBox('soa_part_r2_c2_bg', 144.9, 102.0, 55.0, 7.5, '#ffffff'),
            $this->soaCellText('soa_part_r2_desc', 17.5, 102.0, 125.5, 7.5, 'Less: OWWA Scholarship / Subsidy Deduction', 8.5, 'Montserrat', '#10783c', 'left'),
            $this->soaCellText('soa_part_r2_amt', 146.4, 102.0, 51.5, 7.5, '-{{total_deductions}}', 8.5, 'Montserrat', '#10783c', 'right', '{{total_deductions}}'),

            $this->soaBox('soa_part_r3_c1_bg', 16.0, 109.5, 128.9, 7.5, '#f6f8fb'),
            $this->soaBox('soa_part_r3_c2_bg', 144.9, 109.5, 55.0, 7.5, '#f6f8fb'),
            $this->soaCellText('soa_part_r3_desc', 17.5, 109.5, 125.5, 7.5, 'Total Amount Due', 9.0, 'Montserrat-Bold', '#141414', 'left'),
            $this->soaCellText('soa_part_r3_amt', 146.4, 109.5, 51.5, 7.5, '{{net_amount_due}}', 9.0, 'Montserrat-Bold', '#141414', 'right', '{{net_amount_due}}'),

            // 5. Official Payment Record & Transaction Ledger
            [
                'name' => 'soa_section_ledger',
                'type' => 'text',
                'position' => ['x' => 16.0, 'y' => 120.5],
                'width' => 183.9,
                'height' => 5.0,
                'fontSize' => 8.5,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#4b1b5f',
                'alignment' => 'left',
                'verticalAlignment' => 'middle',
                'content' => 'OFFICIAL PAYMENT RECORD & TRANSACTION LEDGER',
            ],
            [
                'name' => 'soa_ledger',
                'type' => 'table',
                'binding' => '{{soa_ledger}}',
                'content' => '[]',
                'position' => ['x' => 16.0, 'y' => 125.5],
                'width' => 183.9,
                'height' => 70.2,
                'layout_slot_height' => 70.2,
                'showHead' => true,
                'head' => ['Date Paid', 'OR / Invoice No.', 'Amount Paid (PHP)', 'Balance (PHP)'],
                'headWidthPercentages' => [17.4, 28.3, 27.2, 27.1],
                'tableStyles' => [
                    'borderColor' => '#bec3ca',
                    'borderWidth' => 0.25,
                ],
                'headStyles' => [
                    'fontName' => 'Montserrat-Bold',
                    'fontSize' => 8.5,
                    'characterSpacing' => 0,
                    'alignment' => 'center',
                    'verticalAlignment' => 'middle',
                    'lineHeight' => 1.15,
                    'fontColor' => '#3c3c3c',
                    'borderColor' => '#bec3ca',
                    'backgroundColor' => '#eef2f7',
                    'borderWidth' => ['top' => 0.25, 'right' => 0.25, 'bottom' => 0.25, 'left' => 0.25],
                    'padding' => ['top' => 2.2, 'right' => 2.0, 'bottom' => 2.2, 'left' => 2.0],
                ],
                'bodyStyles' => [
                    'fontName' => 'Montserrat',
                    'fontSize' => 8.2,
                    'characterSpacing' => 0,
                    'alignment' => 'center',
                    'verticalAlignment' => 'middle',
                    'lineHeight' => 1.15,
                    'fontColor' => '#141414',
                    'borderColor' => '#bec3ca',
                    'backgroundColor' => '#ffffff',
                    'alternateBackgroundColor' => '#ffffff',
                    'borderWidth' => ['top' => 0.25, 'right' => 0.25, 'bottom' => 0.25, 'left' => 0.25],
                    'padding' => ['top' => 2.0, 'right' => 2.0, 'bottom' => 2.0, 'left' => 2.0],
                ],
                'columnStyles' => [
                    'alignment' => [
                        '0' => 'center',
                        '1' => 'center',
                        '2' => 'right',
                        '3' => 'right',
                    ],
                ],
            ],
            // Ledger Total Bar
            $this->soaBox('soa_total_c1_bg', 16.0, 195.7, 32.0, 7.8, '#f6f8fb'),
            $this->soaBox('soa_total_c2_bg', 48.0, 195.7, 52.0, 7.8, '#f6f8fb'),
            $this->soaBox('soa_total_c3_bg', 100.0, 195.7, 50.0, 7.8, '#f6f8fb'),
            $this->soaBox('soa_total_c4_bg', 150.0, 195.7, 49.9, 7.8, '#f6f8fb'),
            $this->soaCellText('soa_total_label', 16.0, 195.7, 32.0, 7.8, 'Total', 8.5, 'Montserrat-Bold', '#141414', 'center'),
            $this->soaCellText('soa_total_paid_val', 101.0, 195.7, 47.0, 7.8, '{{total_paid}}', 8.5, 'Montserrat-Bold', '#10783c', 'right', '{{total_paid}}'),

            // 6. Summary of Account Box
            [
                'name' => 'soa_section_summary',
                'type' => 'text',
                'position' => ['x' => 16.0, 'y' => 207.0],
                'width' => 183.9,
                'height' => 5.0,
                'fontSize' => 8.5,
                'fontName' => 'Montserrat-Bold',
                'fontColor' => '#4b1b5f',
                'alignment' => 'left',
                'verticalAlignment' => 'middle',
                'content' => 'SUMMARY OF ACCOUNT',
            ],
            $this->soaBox('soa_summary_box_bg', 16.0, 212.0, 183.9, 20.0, '#fcfdff', '#d2d7de'),
            $this->soaCellText('soa_summary_line_1', 20.0, 214.5, 175.9, 5.0, '•   Total Program Fees: {{gross_program_fee}}', 8.5, 'Montserrat', '#323232', 'left', '{{gross_program_fee}}'),
            $this->soaCellText('soa_summary_line_2', 20.0, 219.5, 175.9, 5.0, '•   Total Payments Made / Credited: {{total_paid}}', 8.5, 'Montserrat', '#323232', 'left', '{{total_paid}}'),
            $this->soaCellText('soa_summary_line_3', 20.0, 224.5, 175.9, 5.0, '•   Outstanding Balance: {{outstanding_balance}} (as of {{statement_date}})', 8.5, 'Montserrat-Bold', '#b43c14', 'left', '{{outstanding_balance}}'),
        );

        // 7. Optional Signatories Section (matches Admin toggle slider & Editor toggle)
        if ($showSignatories) {
            array_push(
                $schemas,
                [
                    'name' => 'soa_signatory_left_label',
                    'type' => 'text',
                    'position' => ['x' => 16.0, 'y' => 237.0],
                    'width' => 82.0,
                    'height' => 4.5,
                    'fontSize' => 8.5,
                    'fontName' => 'Montserrat',
                    'fontColor' => '#505050',
                    'alignment' => 'left',
                    'verticalAlignment' => 'middle',
                    'content' => 'Prepared and Certified Correct by:',
                ],
                [
                    'name' => 'soa_signatory_left_line',
                    'type' => 'line',
                    'position' => ['x' => 16.0, 'y' => 255.0],
                    'width' => 82.0,
                    'height' => 0.35,
                    'color' => '#b4b4b4',
                    'readOnly' => true,
                ],
                [
                    'name' => 'soa_signatory_left_name',
                    'type' => 'text',
                    'position' => ['x' => 16.0, 'y' => 257.0],
                    'width' => 82.0,
                    'height' => 4.5,
                    'fontSize' => 9.5,
                    'fontName' => 'Montserrat-Bold',
                    'fontColor' => '#141414',
                    'alignment' => 'left',
                    'verticalAlignment' => 'middle',
                    'content' => 'SALVACION A. COLLAO',
                ],
                [
                    'name' => 'soa_signatory_left_role',
                    'type' => 'text',
                    'position' => ['x' => 16.0, 'y' => 261.5],
                    'width' => 82.0,
                    'height' => 4.0,
                    'fontSize' => 8.0,
                    'fontName' => 'Montserrat',
                    'fontColor' => '#646464',
                    'alignment' => 'left',
                    'verticalAlignment' => 'middle',
                    'content' => 'TVI Accountant',
                ],
                [
                    'name' => 'soa_signatory_right_label',
                    'type' => 'text',
                    'position' => ['x' => 117.9, 'y' => 237.0],
                    'width' => 82.0,
                    'height' => 4.5,
                    'fontSize' => 8.5,
                    'fontName' => 'Montserrat',
                    'fontColor' => '#505050',
                    'alignment' => 'left',
                    'verticalAlignment' => 'middle',
                    'content' => 'Noted by:',
                ],
                [
                    'name' => 'soa_signatory_right_line',
                    'type' => 'line',
                    'position' => ['x' => 117.9, 'y' => 255.0],
                    'width' => 82.0,
                    'height' => 0.35,
                    'color' => '#b4b4b4',
                    'readOnly' => true,
                ],
                [
                    'name' => 'soa_signatory_right_name',
                    'type' => 'text',
                    'position' => ['x' => 117.9, 'y' => 257.0],
                    'width' => 82.0,
                    'height' => 4.5,
                    'fontSize' => 9.5,
                    'fontName' => 'Montserrat-Bold',
                    'fontColor' => '#141414',
                    'alignment' => 'left',
                    'verticalAlignment' => 'middle',
                    'content' => 'MARICRIS N. COLLAO',
                ],
                [
                    'name' => 'soa_signatory_right_role',
                    'type' => 'text',
                    'position' => ['x' => 117.9, 'y' => 261.5],
                    'width' => 82.0,
                    'height' => 4.0,
                    'fontSize' => 8.0,
                    'fontName' => 'Montserrat',
                    'fontColor' => '#646464',
                    'alignment' => 'left',
                    'verticalAlignment' => 'middle',
                    'content' => 'TVI Administrator',
                ],
            );
        }

        return [
            'schema_version' => '1.0',
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'blueprint_preset' => self::SOA_PRESET,
            'page' => [
                'size' => 'letter',
                'orientation' => 'portrait',
                'width_mm' => 215.9,
                'height_mm' => 279.4,
            ],
            'basePdf' => [
                'width' => 215.9,
                'height' => 279.4,
                'padding' => [0, 0, 10, 0],
            ],
            'schemas' => [$schemas],
        ];
    }

    private function soaBox(string $name, float $x, float $y, float $width, float $height, string $fillHex, string $borderHex = '#bec3ca'): array
    {
        return [
            'name' => $name,
            'type' => 'rectangle',
            'position' => ['x' => $x, 'y' => $y],
            'width' => $width,
            'height' => $height,
            'color' => $fillHex,
            'backgroundColor' => $fillHex,
            'borderColor' => $borderHex,
            'borderWidth' => 0.25,
            'radius' => 0,
            'readOnly' => true,
        ];
    }

    private function soaCellText(
        string $name,
        float $x,
        float $y,
        float $width,
        float $height,
        string $content,
        float $fontSize,
        string $fontName,
        string $fontColor,
        string $alignment = 'left',
        ?string $binding = null,
    ): array {
        $field = [
            'name' => $name,
            'type' => 'text',
            'position' => ['x' => $x, 'y' => $y],
            'width' => $width,
            'height' => $height,
            'fontSize' => $fontSize,
            'fontName' => $fontName,
            'fontColor' => $fontColor,
            'alignment' => $alignment,
            'verticalAlignment' => 'middle',
            'dynamicFontSize' => ['min' => max(5.5, round($fontSize * 0.65, 1)), 'max' => $fontSize, 'fit' => 'horizontal'],
            'content' => $content,
        ];

        if ($binding !== null) {
            $field['binding'] = $binding;
        }

        return $field;
    }

    private function torBox(string $name, float $x, float $y, float $width, float $height, string $fillHex): array
    {
        return [
            'name' => $name,
            'type' => 'rectangle',
            'position' => ['x' => $x, 'y' => $y],
            'width' => $width,
            'height' => $height,
            'color' => $fillHex,
            'borderColor' => '#111111',
            'borderWidth' => 0.35,
            'radius' => 0,
            'readOnly' => true,
        ];
    }

    private function torLabel(string $name, float $x, float $y, float $width, float $height, string $text): array
    {
        return [
            'name' => $name,
            'type' => 'text',
            'position' => ['x' => $x, 'y' => $y],
            'width' => $width,
            'height' => $height,
            'fontSize' => 6.8,
            'fontName' => 'Montserrat-Bold',
            'fontColor' => '#111111',
            'alignment' => 'left',
            'verticalAlignment' => 'top',
            'content' => $text,
        ];
    }

    private function torValue(string $name, float $x, float $y, float $width, float $height, string $text, float $fontSize = 6.5, float $lineHeight = 1.28): array
    {
        return [
            'name' => $name,
            'type' => 'text',
            'position' => ['x' => $x, 'y' => $y],
            'width' => $width,
            'height' => $height,
            'fontSize' => $fontSize,
            'lineHeight' => $lineHeight,
            'fontName' => 'Montserrat',
            'fontColor' => '#111111',
            'alignment' => 'left',
            'verticalAlignment' => 'top',
            'content' => $text,
        ];
    }

    private function seedImageAsset(DocumentTemplate $template, string $absolutePath, string $originalName, string $assetType): ?DocumentAsset
    {
        if (! is_file($absolutePath)) {
            return null;
        }

        $stem = pathinfo($originalName, PATHINFO_FILENAME);
        $currentHash = @hash_file('sha256', $absolutePath) ?: null;
        $existing = $template->assets()
            ->where('name', $stem)
            ->latest('id')
            ->first();
        if ($existing && ($currentHash === null || $existing->sha256 === $currentHash)) {
            return $existing;
        }

        try {
            return $this->assetSecurity->storeUploadedFile(
                new UploadedFile($absolutePath, $originalName, 'image/png', null, true),
                $assetType,
                $template->id,
                null,
            );
        } catch (\Throwable) {
            return $existing;
        }
    }
}
