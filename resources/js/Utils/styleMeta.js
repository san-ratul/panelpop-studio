/**
 * Presentation metadata for the guided Video Configuration steps. Values and
 * labels always come from the server catalogs (config/catalog.php +
 * PresentationMode); this module only adds the explanatory copy and the
 * style-swatch mapping shown next to each option. Unknown stored values
 * (legacy custom styles) fall back to neutral copy.
 */

export const visualStyleDescriptions = {
    anime: 'Big expressive eyes, bold line art and saturated skies — classic Japanese animation energy for dramatic or heartfelt stories.',
    simple_2d_cartoon: 'Flat friendly shapes and clean outlines. The approachable look of explainer cartoons and kids\' shorts.',
    animated_2d_cartoon: 'Cartoon shapes with dynamic poses and motion energy — bright, bouncy and expressive.',
    comic_book: 'Thick ink outlines, halftone dots and action bursts — panels straight out of a comic page.',
    storybook: 'Soft painterly children\'s-book illustration: gentle textures, warm light and rounded characters.',
    watercolor: 'Washed, blended color fields with soft edges — dreamy hand-painted story frames.',
    papercut: 'Layered paper-cut shapes with crisp shadows — a crafty, tactile diorama look.',
    claymation: 'Chunky rounded clay characters with soft studio light — stop-motion charm.',
    pixel_art: 'Retro pixel-grid sprites and glowing night palettes — 8-bit game nostalgia.',
};

export function visualStyleDescription(value) {
    return visualStyleDescriptions[value]
        ?? 'Custom style — the stored value is sent to the story and image prompts as-is.';
}

export const presentationModeDescriptions = {
    narrator: 'A single narrator voice tells every scene — the classic storytime feel. No character dialogue audio.',
    dialogue: 'Characters speak the dialogue lines in their own voices; no narration blocks.',
    silent: 'No generated speech at all — pure visuals (and optional music). Renders without TTS credentials.',
    speech_bubbles: 'Comic speech bubbles are rendered onto the frames with the dialogue text; no voice audio required.',
    hybrid: 'Narration blocks and character dialogue lines are mixed — richest audio, most voice generation.',
};

export function presentationModeDescription(value) {
    return presentationModeDescriptions[value]
        ?? 'Audio workflow for scenes — narration, dialogue or text-only presentation.';
}
