<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Gemini\Laravel\Facades\Gemini;

class AiController extends Controller
{
    public function __construct()
    {
        // No need to initialize client - Laravel package handles it
    }

    /**
     * Generate AI report from git commits
     */
    public function generateReport(Request $request): JsonResponse
    {
        // Debug: Log the incoming data
        \Log::info('AI Report Request Data:', $request->all());

        $validator = \Validator::make($request->all(), [
            'commits' => 'required|array|min:1',
            'commits.*.hash' => 'required|string',
            'commits.*.date' => 'required|string',
            'commits.*.message' => 'required|string',
            'commits.*.author' => 'required|string',
            'commits.*.files' => 'nullable|array',
            'length' => 'nullable|string|in:short,light,detailed',
        ]);

        if ($validator->fails()) {
            \Log::error('Validation failed:', $validator->errors()->toArray());
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
                'received_data' => $request->all() // Include received data for debugging
            ], 422);
        }

        try {
            $commits = $request->commits;
            $length = $request->input('length', 'detailed');
            $prompt = $this->buildPrompt($commits, $length);
            
            // Use Laravel Gemini package
            $result = Gemini::generativeModel(model: 'gemini-2.0-flash')->generateContent($prompt);
            $response = $result->text();

            $parsedResponse = $this->parseResponse($response, $length);

            return response()->json([
                'success' => true,
                'data' => $parsedResponse
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate report: ' . $e->getMessage()
            ], 500);
        }
    }

    private function buildPrompt(array $commits, string $length = 'detailed'): string
    {
        $commitSummaries = array_map(function ($commit) {
            $date = explode('T', $commit['date'])[0];
            $files = $commit['files'] ?? [];
            $fileList = '';
            
            if (!empty($files)) {
                $files = array_slice($files, 0, 3);
                $fileList = implode(', ', $files);
                if (count($commit['files']) > 3) {
                    $fileList .= '...';
                }
                $fileList = " | Files: {$fileList}";
            }
            
            return "- {$date} | {$commit['message']}{$fileList}";
        }, $commits);

        $commitList = implode("\n", $commitSummaries);

        // Generate different prompts based on report length
        if ($length === 'light') {
            return "Analyze these git commits and create a very brief accomplishment summary.

Git Commits:
{$commitList}

Provide a concise response in this format:

**Summary:**
[One sentence overview]

**Key Accomplishments:**
- [Top 2-3 accomplishments only]

Keep it minimal and focused on the most important work.";
        } elseif ($length === 'short') {
            return "Analyze these git commits and create a concise accomplishment report.

Git Commits:
{$commitList}

Provide a response in this format:

**Summary:**
[Brief overview of the work done]

**Key Accomplishments:**
- [Accomplishment 1]
- [Accomplishment 2]
- [Accomplishment 3]

Focus on the most significant contributions and impact.";
        } else {
            // Detailed report (default)
            return "Please analyze the following git commits and generate an accomplishment report.

Git Commits:
{$commitList}

Please provide a response in the following format:

**Summary:**
[A brief overview of the work done]

**Key Accomplishments:**
- [Accomplishment 1]
- [Accomplishment 2]
- [Accomplishment 3]

**Technical Highlights:**
- [Technical detail 1]
- [Technical detail 2]

Focus on the impact and value of the changes rather than just listing commits. Group related changes together and highlight the most significant contributions.";
        }
    }

    private function parseResponse(string $response, string $length = 'detailed'): array
    {
        // Debug: Log the actual response
        \Log::info('Gemini Response:', ['response' => $response]);
        
        $text = $response;
        $accomplishments = [];
        $lines = explode("\n", $text);
        
        $inAccomplishments = false;
        $summary = '';
        
        foreach ($lines as $line) {
            $trimmedLine = trim($line);
            
            // Look for summary section
            if (stripos($trimmedLine, '**summary:**') !== false || 
                stripos($trimmedLine, 'summary:') !== false) {
                $inAccomplishments = false;
                continue;
            }
            
            // Look for accomplishments section
            if (stripos($trimmedLine, '**key accomplishments:**') !== false || 
                stripos($trimmedLine, '**accomplishments:**') !== false ||
                stripos($trimmedLine, 'accomplishments:') !== false || 
                stripos($trimmedLine, 'highlights:') !== false) {
                $inAccomplishments = true;
                continue;
            }
            
            // Extract accomplishments
            if ($inAccomplishments && (str_starts_with($trimmedLine, '-') || str_starts_with($trimmedLine, '•'))) {
                $accomplishment = trim(substr($trimmedLine, 1));
                if (!empty($accomplishment)) {
                    $accomplishments[] = $accomplishment;
                }
            } 
            // Extract summary (everything that's not in accomplishments section and not headers)
            else if (!$inAccomplishments && !empty($trimmedLine) && 
                     !str_starts_with($trimmedLine, '**') && 
                     !str_starts_with($trimmedLine, '#') &&
                     !str_starts_with($trimmedLine, '---')) {
                $summary .= $trimmedLine . ' ';
            }
        }
        
        // If no accomplishments found, try to extract from the entire response
        if (empty($accomplishments)) {
            foreach ($lines as $line) {
                $trimmedLine = trim($line);
                if ((str_starts_with($trimmedLine, '-') || str_starts_with($trimmedLine, '•')) && 
                    !empty($trimmedLine) && 
                    strlen($trimmedLine) > 10) {
                    $accomplishment = trim(substr($trimmedLine, 1));
                    if (!empty($accomplishment)) {
                        $accomplishments[] = $accomplishment;
                    }
                }
            }
        }
        
        // If still no accomplishments, create some from the summary
        if (empty($accomplishments) && !empty($summary)) {
            $accomplishments = ['Development work completed during the specified period'];
        }
        
        return [
            'summary' => trim($summary) ?: 'Work completed during the specified period.',
            'accomplishments' => !empty($accomplishments) ? $accomplishments : ['Various development tasks completed'],
        ];
    }
}
