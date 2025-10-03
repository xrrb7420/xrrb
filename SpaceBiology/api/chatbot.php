<?php
/**
 * chatbot.php — AI-powered chatbot using Hugging Face Inference API
 * 
 * Features:
 * - Question Answering using NASA mission context
 * - Text summarization of space-related content
 * - General conversation capabilities
 * - Modular design for easy model switching
 * - Comprehensive logging and error handling
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/cors.php';

require_method('POST');

try {
    $pdo = get_pdo();
    $data = get_json_input();
    if (empty($data)) {
        // Support form-encoded as fallback
        $data = $_POST;
    }
    
    $message = trim((string)($data['message'] ?? ''));
    if ($message === '') {
        json_response(['error' => 'Message required'], 422);
        return;
    }
    
    // Optional: Allow model selection from frontend
    $requestedModel = $data['model'] ?? 'auto';
    $maxTokens = intval_safe($data['max_tokens'] ?? 150, 150);
    
    // Initialize Hugging Face client
    $hfClient = new HuggingFaceClient();
    
    // Start session for conversation context
    ensure_session();
    
    // Get conversation context for follow-up questions
    $conversationContext = getConversationContext();
    
    // Generate AI response based on user input
    $reply = generateChatbotResponse($message, $hfClient, $requestedModel, $maxTokens, $conversationContext);
    
    // Update conversation context
    if ($requestedModel === 'auto' && !str_starts_with($message, '/')) {
        $relevantPubs = searchSB_publication_PMC($message);
        $sources = array_slice($relevantPubs, 0, 3);
        updateConversationContext($message, $reply, $sources);
    }
    
    // Log conversation to database
    try {
        $stmt = $pdo->prepare('INSERT INTO chat_logs (user_message, bot_reply, model_used, created_at) VALUES (?, ?, ?, NOW())');
        $stmt->execute([$message, $reply, $requestedModel]);
    } catch (Exception $e) {
        // Log database error but don't fail the response
        app_log('Database logging failed: ' . $e->getMessage());
    }
    
    // Return successful response
    json_response([
        'reply' => $reply,
        'model_used' => $requestedModel,
        'timestamp' => date('c')
    ], 200);
    
} catch (Throwable $e) {
    app_log('Chatbot error: ' . $e->getMessage());
    json_response([
        'error' => 'I apologize, but I\'m experiencing technical difficulties. Please try again in a moment.',
        'debug' => $e->getMessage() // Remove this in production
    ], 500);
}

/**
 * Generate chatbot response using appropriate AI model
 * 
 * @param string $message User's input message
 * @param HuggingFaceClient $hfClient Initialized HF client
 * @param string $requestedModel Model preference ('auto', 'qa', 'summarization', 'generation')
 * @param int $maxTokens Maximum response length
 * @return string AI-generated response
 */
function generateChatbotResponse(string $message, HuggingFaceClient $hfClient, string $requestedModel = 'auto', int $maxTokens = 150, array $conversationContext = []): string {
    
    // Handle special commands
    if (preg_match('/^\/(\w+)(?:\s+(.*))?$/', trim($message), $matches)) {
        $command = strtolower($matches[1]);
        $args = $matches[2] ?? '';
        
        switch ($command) {
            case 'help':
                return getHelpMessage();
            case 'models':
                return getAvailableModels();
            case 'summarize':
                if (empty($args)) {
                    return "Please provide text to summarize. Example: /summarize Tell me about the Apollo program";
                }
                return $hfClient->summarize(getSampleContentForTopic($args), $maxTokens);
            case 'topics':
                return getAvailableTopics();
            default:
                return "Unknown command: /$command. Type /help for available commands.";
        }
    }
    
    // Use SB_publication_PMC focused Q&A if model is 'auto'
    if ($requestedModel === 'auto') {
        return generateSB_publication_PMC_Response($message, $hfClient, $conversationContext);
    }
    
    // Use specific model if requested
    global $HUGGINGFACE_MODELS;
    switch ($requestedModel) {
        case 'qa':
            return generateSB_publication_PMC_Response($message, $hfClient, $conversationContext);
            
        case 'summarization':
            $relevantPubs = searchSB_publication_PMC($message);
            if (empty($relevantPubs)) {
                return "I'm not sure, this dataset may not contain that information.";
            }
            $content = $relevantPubs[0]['abstract']; // Summarize the most relevant abstract
            $summary = $hfClient->summarize($content, $maxTokens);
            
            // Add source information
            $sources = "\n\nSources:\n• " . $relevantPubs[0]['title'] . " (" . $relevantPubs[0]['pmc_id'] . ")";
            return $summary . $sources;
            
        case 'generation':
            return $hfClient->generateText($message);
            
        default:
            // Fallback to SB_publication_PMC response
            return generateSB_publication_PMC_Response($message, $hfClient, $conversationContext);
    }
}

/**
 * Get sample content based on detected topic in user message
 * TODO: Replace with database queries to real content
 */
function getSampleContentForTopic(string $message): string {
    $sampleData = getSampleNASAData();
    $message = strtolower($message);
    
    // Topic detection based on keywords
    if (preg_match('/\b(apollo|moon|lunar|armstrong|aldrin|neil)\b/', $message)) {
        return $sampleData['missions']['apollo'];
    } elseif (preg_match('/\b(iss|space station|international|orbit|astronaut)\b/', $message)) {
        return $sampleData['missions']['iss'];
    } elseif (preg_match('/\b(mars|rover|red planet|curiosity|perseverance|opportunity|spirit)\b/', $message)) {
        return $sampleData['missions']['mars_rovers'];
    } elseif (preg_match('/\b(biology|life|organism|plant|animal|microgravity|experiment)\b/', $message)) {
        return $sampleData['missions']['space_biology'];
    } elseif (preg_match('/\b(artemis|future|return|gateway|sls|orion)\b/', $message)) {
        return $sampleData['missions']['artemis'];
    }
    
    // Default to general NASA context
    return $sampleData['context_text'];
}

/**
 * Get help message for chatbot commands
 */
function getHelpMessage(): string {
    return "🔬 SB_publication_PMC Assistant:\n\n" .
           "I answer questions based only on the SB_publication_PMC dataset.\n\n" .
           "• Ask questions about space biology research\n" .
           "• Request summaries of publications\n" .
           "• Use commands:\n" .
           "  /help - Show this help\n" .
           "  /topics - Available research topics\n" .
           "  /models - Available AI models\n\n" .
           "Examples:\n" .
           "• 'What are the effects of microgravity on plants?'\n" .
           "• 'How does spaceflight affect bone density?'\n" .
           "• 'Tell me about radiation effects on DNA'\n" .
           "• 'What happens to bacteria in space?'\n\n" .
           "Note: If information isn't in SB_publication_PMC, I'll let you know.";
}

/**
 * Get available AI models information
 */
function getAvailableModels(): string {
    global $HUGGINGFACE_MODELS;
    
    $info = "🤖 Available AI Models:\n\n";
    $info .= "• Q&A Model: " . $HUGGINGFACE_MODELS['qa'] . "\n";
    $info .= "• Summarization: " . $HUGGINGFACE_MODELS['summarization'] . "\n";
    $info .= "• Text Generation: " . $HUGGINGFACE_MODELS['text_generation'] . "\n\n";
    $info .= "The system automatically selects the best model based on your input, ";
    $info .= "or you can specify a model in your request.";
    
    return $info;
}

/**
 * Get available topics for discussion
 */
function getAvailableTopics(): string {
    $publications = getSB_publication_PMC_SampleData()['publications'];
    
    $topics = "🔬 Available Research Topics in SB_publication_PMC:\n\n";
    foreach ($publications as $pub) {
        $topics .= "• " . $pub['title'] . "\n";
        $topics .= "  Authors: " . $pub['authors'] . "\n";
        $topics .= "  PMC ID: " . $pub['pmc_id'] . "\n\n";
    }
    
    $topics .= "You can ask questions about any of these research areas!";
    return $topics;
}

?>



