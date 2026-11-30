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
        $stem = pathinfo($originalName, PATHINFO_FILENAME);
        $existing = $template->assets()
            ->where('name', $stem)
            ->first();
        if ($existing) {
            return $existing;
        }

        if (! is_file($absolutePath)) {
            return null;
        }

        try {
            return $this->assetSecurity->storeUploadedFile(
                new UploadedFile($absolutePath, $originalName, 'image/png', null, true),
                $assetType,
                $template->id,
                null,
            );
        } catch (\Throwable) {
            return null;
        }
    }
}
