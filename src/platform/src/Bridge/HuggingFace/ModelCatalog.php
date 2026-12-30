<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Platform\Bridge\HuggingFace;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog;

/**
 * Popular models of Hugging Face Inference Providers, use ModelApiCatalog to resolve any other model.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class ModelCatalog extends AbstractModelCatalog
{
    /**
     * @param array<string, array{class: class-string, capabilities: list<Capability>, label?: non-empty-string}> $additionalModels
     */
    public function __construct(array $additionalModels = [])
    {
        // STATIC LIST START
        // This list is generated from external metadata. Run dev/update-model-catalogs.php to refresh it.
        $defaultModels = [
            'Alibaba-NLP/gte-reranker-modernbert-base' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'Amazon-FMR/Ergo' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Arunavaonly/Bangla-twoclass-Sentiment-Analyzer' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'Ateeqq/ai-vs-human-image-detector' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'BAAI/bge-base-en-v1.5' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'BAAI/bge-large-en-v1.5' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'BAAI/bge-large-zh-v1.5' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'BAAI/bge-m3' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'BAAI/bge-reranker-base' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'BAAI/bge-reranker-large' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'BAAI/bge-reranker-v2-m3' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'BAAI/bge-small-en-v1.5' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'BAAI/bge-small-zh-v1.5' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'Babelscape/wikineural-multilingual-ner' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'ByteDance-Seed/UI-TARS-1.5-7B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'CohereLabs/c4ai-command-a-03-2025' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'CohereLabs/c4ai-command-r-08-2024' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'CohereLabs/c4ai-command-r-plus-08-2024' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'CohereLabs/c4ai-command-r7b-12-2024' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'CohereLabs/command-a-plus-05-2026-bf16' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'EbanLee/kobart-summary-v3' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'FacebookAI/roberta-base' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'FacebookAI/roberta-large' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'FacebookAI/xlm-roberta-base' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'FacebookAI/xlm-roberta-large' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'Falconsai/nsfw_image_detection' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'Falconsai/text_summarization' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Freepik/nsfw_image_detector' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'Gryphe/MythoMax-L2-13b' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Helsinki-NLP/opus-mt-ROMANCE-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-ar-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-de-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-en-de' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-en-es' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-en-fr' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-en-ru' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-en-zh' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-es-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-fr-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-it-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-ko-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-mul-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-nl-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-ru-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-tc-big-ar-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'Helsinki-NLP/opus-mt-zh-en' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'ISxOdin/vit-base-oxford-iiit-pets' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'IlyaGusev/rut5_base_headline_gen_telegram' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'LiquidAI/LFM2.5-24B-A2B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'LiquidAI/LFM3-1.7B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'MilaNLProc/xlm-emo-t' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MiniMaxAI/MiniMax-M2.5' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'MiniMaxAI/MiniMax-M3' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'MiniMaxAI/MiniMax-M3.1-Flash' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'MoritzLaurer/DeBERTa-v3-base-mnli-fever-anli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/DeBERTa-v3-large-mnli-fever-anli-ling-wanli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/DeBERTa-v3-xsmall-mnli-fever-anli-ling-binary' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/bge-m3-zeroshot-v2.0' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/deberta-v3-base-zeroshot-v1.1-all-33' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/deberta-v3-base-zeroshot-v2.0' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/deberta-v3-large-zeroshot-v2.0' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/deberta-v3-xsmall-zeroshot-v1.1-all-33' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/mDeBERTa-v3-base-mnli-xnli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/mDeBERTa-v3-base-xnli-multilingual-nli-2mil7' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/multilingual-MiniLMv2-L6-mnli-xnli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'MoritzLaurer/xtremedistil-l6-h256-zeroshot-v1.1-all-33' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'NeuML/pubmedbert-base-embeddings' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'OpenMed/OpenMed-NER-AnatomyDetect-ElectraMed-109M' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'OpenMed/OpenMed-NER-DNADetect-SuperMedical-125M' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'OpenMed/OpenMed-NER-DiseaseDetect-BioMed-335M' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'OpenMed/OpenMed-NER-DiseaseDetect-SuperClinical-434M' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'OpenMed/OpenMed-NER-GenomicDetect-PubMed-109M' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'OpenMed/OpenMed-NER-OrganismDetect-BioMed-109M' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'OpenMed/OpenMed-NER-PharmaDetect-ModernClinical-149M' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'OpenMed/OpenMed-NER-PharmaDetect-SuperClinical-434M' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'OrdalieTech/Solon-embeddings-large-0.1' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'ParkJunSeong/PIILOT_NER_Model' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'PrimeIntellect/INTELLECT-4' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'ProsusAI/finbert' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'Qwen/Qwen2.5-72B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen2.5-Coder-32B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                ],
            ],
            'Qwen/Qwen2.5-VL-72B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-14B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-235B-A22B-Instruct-2507' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-30B-A3B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-32B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-Coder-30B-A3B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                ],
            ],
            'Qwen/Qwen3-Coder-480B-A35B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-Coder-Next' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-Next-80B-A3B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-Reranker-0.6B' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'Qwen/Qwen3-VL-235B-A22B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-VL-30B-A3B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3-VL-8B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3.5-27B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3.5-35B-A3B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3.5-397B-A17B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3.5-9B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3.6-27B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3.6-35B-A3B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3.8-2.4T-A95B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen3.8-27B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Qwen/Qwen4-35B-A3B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'RadixArk/DaisyRose-27B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'RekaAI/reka-edge-2603' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Sao10K/L3-8B-Lunaris-v1' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'Snowflake/snowflake-arctic-embed-l-v2.0' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'StanfordAIMI/stanford-deidentifier-base' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'StephanAkkerman/FinTwitBERT-sentiment' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'T-Systems-onsite/cross-en-de-roberta-sentence-transformer' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'WhereIsAI/UAE-Large-V1' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'XiaomiMiMo/MiMo-V2.6-Flash-RL' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'XiaomiMiMo/MiMo-V2.6-Pro-RL' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'YituTech/conv-bert-base' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'allenai/specter2_base' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'almanach/camembert-base' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'amunchet/rorshark-vit-base' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'aubmindlab/bert-base-arabertv02' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'cahya/t5-base-indonesian-summarization-cased' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'cambridgeltl/SapBERT-from-PubMedBERT-fulltext' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'cardiffnlp/twitter-roberta-base-sentiment' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'cardiffnlp/twitter-roberta-base-sentiment-latest' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'cardiffnlp/twitter-xlm-roberta-base-sentiment' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'chriamue/bird-species-classifier' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'cl-nagoya/ruri-v3-reranker-310m' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cnicu/t5-small-booksum' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'cointegrated/rubert-base-cased-nli-threeway' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'cross-encoder/mmarco-mMiniLMv2-L12-H384-v1' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/ms-marco-MiniLM-L12-v2' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/ms-marco-MiniLM-L2-v2' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/ms-marco-MiniLM-L4-v2' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/ms-marco-MiniLM-L6-v2' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/ms-marco-TinyBERT-L2' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/ms-marco-TinyBERT-L2-v2' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/msmarco-MiniLM-L12-en-de-v1' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/stsb-distilroberta-base' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/stsb-roberta-base' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'cross-encoder/stsb-roberta-large' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'csarron/bert-base-uncased-squad-v1' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'csarron/mobilebert-uncased-squad-v2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'csebuetnlp/mT5_multilingual_XLSum' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'cybersectony/phishing-email-detection-distilbert_v2.4.1' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'd0rj/rut5-base-summ' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'dbmdz/bert-large-cased-finetuned-conll03-english' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepseek-ai/DeepSeek-R1-0528' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V3' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V3.1' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V3.2' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V4-Flash' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V4-Flash-0731' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V4-Flash-Vision-Exp' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V4-Pro' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V4-Pro-0813' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V4.1-Flash' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V4.1-Flash-1017' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepseek-ai/DeepSeek-V4.1-Flash-1214' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'deepset/bert-base-cased-squad2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepset/bert-large-uncased-whole-word-masking-squad2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepset/bert-medium-squad2-distilled' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepset/deberta-v3-large-squad2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepset/minilm-uncased-squad2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepset/roberta-base-squad2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepset/roberta-base-squad2-distilled' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepset/tinyroberta-squad2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepset/xlm-roberta-base-squad2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepset/xlm-roberta-large-squad2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'deepvk/USER2-base' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'distilbert/distilbert-base-cased-distilled-squad' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'distilbert/distilbert-base-uncased' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'distilbert/distilbert-base-uncased-distilled-squad' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'distilbert/distilbert-base-uncased-finetuned-sst-2-english' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'distilbert/distilroberta-base' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'dmis-lab/biobert-large-cased-v1.1-squad' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'dragonkue/bge-reranker-v2-m3-ko' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'dslim/bert-base-NER' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'emilyalsentzer/Bio_ClinicalBERT' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'facebook/bart-large-cnn' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'facebook/bart-large-mnli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'facebook/bart-large-xsum' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'facebook/deit-tiny-patch16-224' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'facebook/detr-resnet-101' => [
                'class' => ObjectDetection::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'facebook/detr-resnet-50' => [
                'class' => ObjectDetection::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'facebook/mask2former-swin-base-coco-panoptic' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'facebook/mask2former-swin-large-ade-semantic' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'facebook/mask2former-swin-large-coco-panoptic' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'facebook/mask2former-swin-large-mapillary-vistas-panoptic' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'facebook/mask2former-swin-large-mapillary-vistas-semantic' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'facebook/mask2former-swin-tiny-coco-instance' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'fashn-ai/fashn-human-parser' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'finiteautomata/bertweet-base-sentiment-analysis' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'giacomoarienti/nsfw-classifier' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'google-bert/bert-base-cased' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'google-bert/bert-base-multilingual-cased' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'google-bert/bert-base-multilingual-uncased' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'google-bert/bert-base-uncased' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'google-bert/bert-large-cased-whole-word-masking-finetuned-squad' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'google-bert/bert-large-uncased' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'google-bert/bert-large-uncased-whole-word-masking-finetuned-squad' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'google-t5/t5-base' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'google-t5/t5-large' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'google-t5/t5-small' => [
                'class' => Translation::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'google/bigbird-pegasus-large-arxiv' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'google/bigbird-pegasus-large-pubmed' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'google/embeddinggemma-300m' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'google/gemma-3-12b-it' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'google/gemma-3-27b-it' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'google/gemma-3-4b-it' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'google/gemma-4-26B-A4B-it' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'google/gemma-4-31B-it' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'google/mobilenet_v2_1.0_224' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'google/pegasus-xsum' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'google/tapas-base-finetuned-wtq' => [
                'class' => TableQuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'google/tapas-large-finetuned-wtq' => [
                'class' => TableQuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'google/vit-base-patch16-224' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'google/vit-base-patch16-384' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'google/vit-large-patch16-384' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'hindsight-ai/hs-rerank-1' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'hotchpotch/japanese-reranker-xsmall-v2' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'ibm-granite/granite-4.2-8b' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'inclusionAI/LingSante-3.1-air-VL' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'intfloat/e5-base-v2' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'intfloat/multilingual-e5-base' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'intfloat/multilingual-e5-large' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'intfloat/multilingual-e5-large-instruct' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'intfloat/multilingual-e5-small' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'j-hartmann/emotion-english-distilroberta-base' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'jhgan/ko-sroberta-multitask' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'joeddav/xlm-roberta-large-xnli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'jonathandinu/face-parsing' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'knkarthick/MEETING_SUMMARY' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'kredor/punctuate-all' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'livekit/turn-detector' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'lxyuan/distilbert-base-multilingual-cased-sentiments-student' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'mattmdjaga/segformer_b2_clothes' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'meta-llama/Llama-3.1-70B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                ],
            ],
            'meta-llama/Llama-3.1-8B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'meta-llama/Llama-3.2-3B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'meta-llama/Llama-3.3-70B-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'meta-llama/Llama-4-Maverick-17B-128E-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'meta-llama/Llama-4-Scout-17B-16E-Instruct' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'meta-llama/Llama-Guard-4-12B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                ],
            ],
            'meta-models/Muse-Glimmer-1.5-30B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'meta-models/Muse-Glimmer-30B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'meta-models/Muse-Spark-Open-816B-A42B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'microsoft/deberta-v3-base' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'microsoft/deberta-v3-large' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'microsoft/llmlingua-2-bert-base-multilingual-cased-meetingbank' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'microsoft/llmlingua-2-xlm-roberta-large-meetingbank' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'microsoft/mdeberta-v3-base' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'microsoft/phi-4' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'microsoft/resnet-50' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'microsoft/swinv2-tiny-patch4-window16-256' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'mistralai/Mistral-Large-4-1T-A52B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'mistralai/NemoChonk-Flash-422B-A24B-Preview' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'mistralai/NemoChonk-Nano-95B-A7B-Preview' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'mixedbread-ai/deepset-mxbai-embed-de-large-v1' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'mixedbread-ai/mxbai-embed-large-v1' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'mixedbread-ai/mxbai-rerank-base-v2' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'mixedbread-ai/mxbai-rerank-large-v2' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'mixedbread-ai/mxbai-rerank-xsmall-v1' => [
                'class' => Reranker::class,
                'capabilities' => [
                    Capability::INPUT_MULTIPLE,
                    Capability::RERANKING,
                ],
            ],
            'ml6team/keyphrase-extraction-kbir-inspec' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'monologg/koelectra-base-v3-finetuned-korquad' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'monologg/koelectra-small-v2-distilled-korquad-384' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'moonshotai/Kimi-K2.5' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                ],
            ],
            'moonshotai/Kimi-K2.6' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'moonshotai/Kimi-K2.7-Code' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'moonshotai/Kimi-K3' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'moonshotai/Kimi-K3.1-Pro' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'mrm8488/bert-mini2bert-mini-finetuned-cnn_daily_mail-summarization' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'nateraw/vit-age-classifier' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'ncbi/MedCPT-Cross-Encoder' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'neuralmind/bert-base-portuguese-cased' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'neuralmind/bert-large-portuguese-cased' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'nlpai-lab/KURE-v1' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'nlpaueb/legal-bert-base-uncased' => [
                'class' => FillMask::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'nlptown/bert-base-multilingual-uncased-sentiment' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'nvidia/NVIDIA-Nemotron-3-Super-120B-A12B-FP8' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'nvidia/NVIDIA-Nemotron-3-Ultra-550B-A55B-BF16' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'nvidia/NVIDIA-Nemotron-3.5-Lightning-30B-A3B-BF16' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'nvidia/NVIDIA-Nemotron-3.5-Super-VL-120B-A12B-BF16' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'nvidia/dragon-multiturn-context-encoder' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'nvidia/dragon-multiturn-query-encoder' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'nvidia/mit-b0' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'nvidia/mit-b2' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'nvidia/segformer-b0-finetuned-ade-512-512' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'nvidia/segformer-b2-finetuned-ade-512-512' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'nvidia/segformer-b3-finetuned-ade-512-512' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'nvidia/segformer-b5-finetuned-ade-640-640' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'obi/deid_roberta_i2b2' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'oliverguhr/fullstop-punctuation-multilang-large' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'openai/gpt-oss-120b' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'openai/gpt-oss-20b' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'openai/gpt-oss-safeguard-20b' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                ],
            ],
            'openai/whisper-large-v3' => [
                'class' => SpeechRecognition::class,
                'capabilities' => [
                    Capability::INPUT_AUDIO,
                    Capability::OUTPUT_TEXT,
                    Capability::SPEECH_TO_TEXT,
                ],
            ],
            'openai/whisper-large-v3-turbo' => [
                'class' => SpeechRecognition::class,
                'capabilities' => [
                    Capability::INPUT_AUDIO,
                    Capability::OUTPUT_TEXT,
                    Capability::SPEECH_TO_TEXT,
                ],
            ],
            'openmmlab/upernet-convnext-tiny' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'philschmid/bart-large-cnn-samsum' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'protectai/deberta-v3-base-prompt-injection-v2' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'pszemraj/led-large-book-summary' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'pszemraj/long-t5-tglobal-base-sci-simplify' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'reflection/Beam-1.0-501B-A23B' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'rizvandwiki/gender-classification' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'rizvandwiki/gender-classification-2' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'sayeed99/segformer_b3_clothes' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'sentence-transformers/all-MiniLM-L12-v2' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/all-MiniLM-L6-v2' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/all-mpnet-base-v2' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/distiluse-base-multilingual-cased-v1' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/multi-qa-MiniLM-L6-cos-v1' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/multi-qa-mpnet-base-dot-v1' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/paraphrase-MiniLM-L3-v2' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/paraphrase-MiniLM-L6-v2' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/paraphrase-mpnet-base-v2' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sentence-transformers/paraphrase-multilingual-mpnet-base-v2' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'shi-labs/oneformer_ade20k_swin_large' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'shi-labs/oneformer_ade20k_swin_tiny' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'shi-labs/oneformer_cityscapes_swin_large' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'shi-labs/oneformer_coco_swin_large' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'sileod/deberta-v3-base-tasksource-nli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'skt/kobert-base-v1' => [
                'class' => Embeddings::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::EMBEDDINGS,
                ],
            ],
            'sshleifer/distilbart-cnn-12-6' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'sshleifer/distilbart-cnn-6-6' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'sshleifer/distilbart-xsum-12-6' => [
                'class' => Summarization::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_TEXT,
                ],
            ],
            'stabilityai/stable-diffusion-3-medium-diffusers' => [
                'class' => TextToImage::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                    Capability::OUTPUT_IMAGE,
                    Capability::TEXT_TO_IMAGE,
                ],
            ],
            'tabularisai/multilingual-sentiment-analysis' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'tasksource/ModernBERT-base-nli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'tasksource/deberta-small-long-nli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'tencent/Hy4' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'tencent/Hy4-flash' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'tencent/Hy4.1-flash' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'thinkingmachines/Inkling-2-Mini' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'thinkingmachines/Inkling-2-Small' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'timpal0l/mdeberta-v3-base-squad2' => [
                'class' => QuestionAnswering::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'tue-mps/coco_panoptic_eomt_large_640' => [
                'class' => ImageSegmentation::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'typeform/distilbert-base-uncased-mnli' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'umm-maybe/AI-image-detector' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_IMAGE,
                ],
            ],
            'valhalla/distilbart-mnli-12-1' => [
                'class' => ZeroShotClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'w11wo/indonesian-roberta-base-posp-tagger' => [
                'class' => TokenClassification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'yangheng/deberta-v3-base-absa-v1.1' => [
                'class' => Classification::class,
                'capabilities' => [
                    Capability::INPUT_TEXT,
                ],
            ],
            'zai-org/GLM-4.6' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                ],
            ],
            'zai-org/GLM-4.7' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'zai-org/GLM-4.7-Flash' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'zai-org/GLM-5' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                ],
            ],
            'zai-org/GLM-5.2' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'zai-org/GLM-5.3' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'zai-org/GLM-5.3-Flash' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::INPUT_IMAGE,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
            'zai-org/GLM-5.4' => [
                'class' => Completions::class,
                'capabilities' => [
                    Capability::INPUT_MESSAGES,
                    Capability::OUTPUT_TEXT,
                    Capability::OUTPUT_STREAMING,
                    Capability::TOOL_CALLING,
                    Capability::OUTPUT_STRUCTURED,
                ],
            ],
        ];
        // STATIC LIST END

        $this->models = array_merge($defaultModels, $additionalModels);
    }
}
