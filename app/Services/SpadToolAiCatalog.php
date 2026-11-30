<?php

namespace App\Services;

final class SpadToolAiCatalog
{
    public const TASKS = [
        281 => ['edit', 'Redesign the interior in the reference photograph. Preserve walls, openings, viewpoint and scale.'],
        282 => ['edit', 'Propose a new facade finish and composition for the photographed building. Preserve its footprint and adjacent buildings.'],
        283 => ['generate', 'Create a concept visualization for cabinetry. Use the requested layout, finishes and brief. Avoid fabricated dimensions.'],
        284 => ['generate', 'Create a site landscaping concept with circulation, planting and outdoor uses described in the brief.'],
        285 => ['generate', 'Visualize the garden and villa landscape concept with the brief’s style and site constraints.'],
        286 => ['generate', 'Visualize a retail shop that fits the products, customer circulation and identity in the brief.'],
        287 => ['generate', 'Visualize a workplace with the activity zones, style and furniture requirements given in the brief.'],
        288 => ['edit', 'Turn the architectural sketch into a realistic render preserving its composition and key geometry.'],
        289 => ['edit', 'Turn the schematic architectural model screenshot into a realistic render while preserving geometry and framing.'],
        290 => ['generate', 'Create a schematic conceptual floor plan showing the requested zones and their relationships. No fabricated dimensions, seals, or code compliance claims.'],
        291 => ['edit', 'Virtually furnish the property shown while preserving its structural elements, existing openings and view.'],
        292 => ['edit', 'Remove only the objects identified in the brief; inpaint the exposed surfaces and keep the rest of the photograph intact.'],
        293 => ['edit', 'Change only the paint color of the specified walls. Preserve their texture, lighting, trim, openings and nearby objects.'],
        294 => ['edit', 'Replace only the indicated floor finish. Respect the room geometry, boundaries, lighting and perspective.'],
        295 => ['edit', 'Create a conceptual renovation visualization of the photographed building according to the brief. Keep the viewpoint.'],
        296 => ['edit', 'Enhance clarity, exposure and visible detail of this architectural image. Preserve geometry and avoid adding objects.'],
        297 => ['vision', 'List only observable visual conditions, uncertainties and areas for an in-person qualified inspection. Do not diagnose structural safety or infer hidden defects.'],
        298 => ['text', 'Draft a professional Persian architecture proposal with scope, deliverables, phased work and assumptions. Mark missing facts and commercial terms as placeholders.'],
        299 => ['generate', 'Create a real-estate promotional poster concept based on the brief. Do not invent property facts or contact details; reserve editable space for text.'],
        333 => ['vision', 'Transcribe only the visible source text in its original language and reading order. Preserve line breaks. Mark illegible spans as [ناخوانا]. Do not translate, infer, summarize, or add introductory text.'],
    ];
}
