/**
 * GENERATED — do not edit; run `npm run generate` in packages/contracts.
 * Source of truth: packages/contracts/schemas/analysis-model.json
 */
/**
 * One entry of GET /api/v1/analysis/models (T-020): `auto`, a live local model, or a curated hosted model. An entry is selectable by being listed; there is no availability flag.
 */
export interface AnalysisModel {
  id: string;
  display_name: string;
  engine: 'auto' | 'local' | 'anthropic' | 'openrouter';
  /**
   * Relative cost of one analysis. For `auto`, the cost of the step it tries first.
   */
  cost_class: 'free' | 'cheap' | 'standard' | 'premium';
  default: boolean;
  /**
   * Hosted entries only: USD per million input tokens.
   */
  price_prompt_per_mtok?: number | null;
  /**
   * Hosted entries only: USD per million output tokens.
   */
  price_completion_per_mtok?: number | null;
}
