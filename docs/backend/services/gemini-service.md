# GeminiService

`app/Services/GeminiService.php` is the most critical component in the TechyNews repository. It orchestrates all calls to Google Gemini 2.0 (and fallback OpenRouter models) for content synthesis.

## Core Responsibilities

### 1. `generateIdeas(array $scoutedArticles)`
Takes a list of raw RSS data and prompts Gemini to act as an editorial director. It returns a JSON structure containing 3-5 unique, high-value editorial angles that combine multiple sources into a coherent narrative.

### 2. `generateDraft(array $idea)`
The heaviest operation. It uses **Blueprint Prompting** to instruct Gemini to write a 1500-2000 word technical deep-dive. 
- Demands the output in valid, raw HTML (`<h1>`, `<h2>`, `<p>`, `<ul>`, `<blockquote>`).
- Enforces tone guidelines (senior developer, objective, no fluff).
- Injects the `current_date` to prevent temporal hallucinations.

### 3. `translateArticle(string $title, string $summary, string $content, string $targetLocale)`
Handles on-demand translation of the `title`, `summary`, and `content`.
- Uses Blueprint Prompting with explicit XML input blocks (`<input_title>`, `<input_summary>`, `<input_content>`) to prevent AI models from echoing example placeholders.
- Enforces strict anti-placeholder validation using `Article::isInvalidTranslation()` before saving or returning.
- Caches the result in the `translations` JSON column of the `Article` model.

## API Integration & Fallbacks

- **OpenRouter Integration:** Due to rate limits, `GeminiService` routes traffic through OpenRouter, falling back to Native Gemini (`gemini-3.5-flash-lite`, `gemini-3.8-flash`, `gemini-3.6-flash`, `gemini-3.1-pro-preview`) and Groq when OpenRouter is unavailable.
- **Fallback Chain:** If primary models fail or hit 402/429, `GeminiService` cascades through OpenRouter free models, then Native Gemini, then Groq.
- **JSON HTML-Attribute Repair:** `extractJson()` automatically repairs unescaped double quotes inside HTML tag attributes (e.g., `<figure class="my-6">`) when AI models emit HTML inside JSON strings, preventing translation decode failures.
- **Timeouts:** API calls have aggressive timeout bounds to prevent PHP worker exhaustion during API degraded states.
