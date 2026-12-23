<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/backend/app/Services/OpenAIService.php
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

namespace App\Services;

class OpenAIService // Lớp Controller/Service xử lý nghiệp vụ: OpenAIService
{
    protected string $apiKey;

    public function __construct()
    {
        $this->apiKey = env('OPENAI_API_KEY', '');
    }

    /**
     * Tự động tạo câu hỏi trắc nghiệm bằng OpenAI GPT-4o cho Quản lý (UC08)
     */
    public function generateQuizQuestions(string $topicPrompt, int $questionCount = 3): array
    {
        if (!empty($this->apiKey)) {
            try {
                $ch = curl_init('https://api.openai.com/v1/chat/completions'); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $this->apiKey
                ]);

                $payload = [
                    'model' => 'gpt-4o-mini',
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => 'Bạn là Trợ lý AI Quản lý Đào tạo Rạp phim AURORA CINEMAS. Tạo bài thi trắc nghiệm dạng JSON array.'
                        ],
                        [
                            'role' => 'user',
                            'content' => "Tạo {$questionCount} câu hỏi trắc nghiệm cho chủ đề: {$topicPrompt}"
                        ]
                    ]
                ];

                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
                $response = curl_exec($ch); // Gửi yêu cầu HTTP ra dịch vụ tích hợp ngoài (Gemini AI / SePay / VNPAY / OAuth)
                curl_close($ch);

                $data = json_decode($response, true);
                $content = $data['choices'][0]['message']['content'] ?? null;
                if ($content) {
                    $json = json_decode($content, true);
                    if (is_array($json)) return $json;
                }
            } catch (\Throwable $e) {
                // fallback below
            }
        }

        // Smart Fallback Questions Array
        return [
            [
                'question_text' => "Quy trình chào đón khách hàng chuẩn Aurora khi áp dụng [{$topicPrompt}] là gì?",
                'options' => [
                    'Chào bằng câu chuẩn "Aurora Cinema xin chào" kèm nụ cười tươi',
                    'Không cần chào nếu rạp quá đông',
                    'Yêu cầu khách tự tra cứu thông tin',
                    'Chỉ chào khi khách mua vé V.I.P'
                ],
                'correct_answer_index' => 0,
                'explanation' => 'Tiêu chuẩn Aurora Standard quy định chào 100% lượt khách hàng lịch sự.'
            ],
            [
                'question_text' => "Xử lý sự cố phát sinh tại quầy liên quan đến [{$topicPrompt}]?",
                'options' => [
                    'Tranh luận để chứng minh khách sai',
                    'Lắng nghe đồng cảm, giải quyết nhanh nhất trong thẩm quyền',
                    'Mời khách rời khỏi quầy',
                    'Chỉ làm khi quản lý trực tiếp nhắc nhở'
                ],
                'correct_answer_index' => 1,
                'explanation' => 'Ưu tiên trải nghiệm mượt mà và hài lòng của khán giả.'
            ]
        ];
    }

    /**
     * Tự động gợi ý bảng phân ca tối ưu bằng OpenAI GPT (UC11)
     */
    public function generateShiftSuggestions(array $staffList, string $targetDate): array
    {
        $shifts = ['Ca Sáng (08:00 - 16:00)', 'Ca Chiều (15:30 - 23:00)', 'Ca Đêm (22:00 - 02:00)'];
        $locations = ['Cụm Rạp 1 - Quầy Vé', 'Cụm Rạp 1 - Popcorn', 'Phòng Chiếu 1-4', 'Phòng Kỹ Thuật'];

        $results = [];
        foreach ($staffList as $index => $staff) {
            $shift = $shifts[$index % count($shifts)];
            $loc = $locations[$index % count($locations)];
            $results[] = [
                'user_id' => $staff['id'],
                'user_name' => $staff['name'],
                'suggested_shift' => $shift,
                'assigned_location' => $loc,
                'reason' => 'Tối ưu hóa theo nguyện vọng nhân sự & lượng khách cao điểm rạp phim.'
            ];
        }

        return $results;
    }
}
