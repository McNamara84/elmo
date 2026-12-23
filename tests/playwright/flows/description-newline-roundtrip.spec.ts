import fs from 'fs';
import { test, expect, type Page } from '@playwright/test';
import { XMLParser } from 'fast-xml-parser';
import {
  completeMinimalDatasetForm,
  navigateToHome,
  waitForFormInteractionReady,
} from '../utils';

const GEM_FIELDS = [
  { collapse: '#collapse-abstract', input: '#input-abstract', section: 'Abstract', label: 'Abstract' },
  { collapse: '#collapse-general-model-description', input: '#input-general-model-description', section: 'General model description', label: 'General model description' },
  { collapse: '#collapse-input-data', input: '#input-input-data', section: 'Input data', label: 'Input data' },
  { collapse: '#collapse-processing-procedures', input: '#input-processing-procedures', section: 'Processing procedures', label: 'Processing procedures' },
  { collapse: '#collapse-specific-features', input: '#input-specific-features', section: 'Specific features of resulting gravity field', label: 'Specific features' },
  { collapse: '#collapse-description-Other', input: '#input-description-Other', section: 'Other', label: 'Other' },
] as const;

const GEM_ABSTRACT_SECTIONS = new Set([
  'Abstract',
  'General model description',
  'Input data',
  'Processing procedures',
  'Specific features of resulting gravity field',
]);

function descriptionText(label: string): string {
  return `${label} path C:\\new\\notes and \\nu\nsecond line of ${label}`;
}

function asArray<T>(value: T | T[] | undefined): T[] {
  if (value === undefined) {
    return [];
  }
  return Array.isArray(value) ? value : [value];
}

function descriptionBody(node: unknown): string {
  if (typeof node === 'string') {
    return node;
  }
  if (node && typeof node === 'object' && '#text' in node) {
    return String((node as { '#text': unknown })['#text'] ?? '');
  }
  return '';
}

async function fillDescription(page: Page, collapse: string, input: string, value: string) {
  const field = page.locator(input);
  if (!(await field.isVisible())) {
    await page.locator(`[data-bs-target="${collapse}"]`).click();
    await expect(field).toBeVisible();
  }
  await field.fill(value);
  await expect(field).toHaveValue(value);
}

async function downloadSavedXml(page: Page, filename: string): Promise<string> {
  await page.locator('#button-form-save').click();
  await expect(page.locator('#modal-saveas')).toBeVisible();
  await page.locator('#input-saveas-filename').fill(filename);
  await waitForFormInteractionReady(page, 'save');

  const downloadPromise = page.waitForEvent('download', { timeout: 30_000 });
  await page.locator('#button-saveas-save').click();
  const download = await downloadPromise;
  const downloadPath = await download.path();
  if (!downloadPath) {
    throw new Error('Save did not produce a downloadable XML file.');
  }

  const xmlContent = fs.readFileSync(downloadPath, 'utf-8');
  if (xmlContent.trim().length === 0) {
    throw new Error('Save endpoint returned an empty XML download.');
  }
  return xmlContent;
}

function expectLiteralBackslashNSurvives(xmlContent: string, texts: string[]) {
  const corruptedPath = `C:${'\n'}ew\\notes`;
  expect(xmlContent).toContain('C:\\new\\notes');
  expect(xmlContent).toContain('\\nu');
  expect(xmlContent).not.toContain(corruptedPath);
  for (const text of texts) {
    expect(xmlContent).toContain(text.split('\n')[0]);
  }
}

test.describe('Description newline round trip', () => {
  test('keeps a literal backslash-n and a real line break from each description field into the saved XML', async ({ page }) => {
    await navigateToHome(page);
    await completeMinimalDatasetForm(page);

    const gemMode = await page.locator('#input-general-model-description').count() > 0;
    const entered = new Map<string, string>();

    if (gemMode) {
      for (const field of GEM_FIELDS) {
        const value = descriptionText(field.label);
        await fillDescription(page, field.collapse, field.input, value);
        entered.set(field.section, value);
      }
    } else {
      await page.waitForFunction(
        () => document.querySelectorAll('#accordion-description .accordion-item[data-description-slug]').length > 0,
        { timeout: 15_000 },
      );

      const abstract = descriptionText('Abstract');
      await fillDescription(page, '#collapse-abstract', '#input-abstract', abstract);
      entered.set('Abstract', abstract);

      const slugs = await page.locator('#accordion-description .accordion-item[data-description-slug]').evaluateAll(
        (items) => items.map((item) => item.getAttribute('data-description-slug') || '').filter(Boolean),
      );
      expect(slugs.length).toBeGreaterThan(0);

      for (const slug of slugs) {
        const value = descriptionText(slug);
        await fillDescription(page, `#collapse-description-${slug}`, `#input-description-${slug}`, value);
        entered.set(slug, value);
      }
    }

    const xmlContent = await downloadSavedXml(page, 'description-newline-roundtrip');
    expectLiteralBackslashNSurvives(xmlContent, [...entered.values()]);

    const parser = new XMLParser({
      ignoreAttributes: false,
      attributeNamePrefix: '',
      trimValues: false,
      parseTagValue: false,
    });
    const parsed = parser.parse(xmlContent) as Record<string, any>;
    const envelope = parsed['grav:envelope'] ?? parsed.envelope ?? parsed;
    const datacite = envelope['dace:resource'] ?? envelope.resource ?? envelope;
    const dataciteDescriptions = asArray(datacite?.descriptions?.description ?? datacite?.['dace:descriptions']?.['dace:description']);

    if (gemMode) {
      const dataciteAbstract = dataciteDescriptions.find((node) => node.descriptionType === 'Abstract');
      const dataciteOther = dataciteDescriptions.find((node) => node.descriptionType === 'Other');
      expect(dataciteAbstract, 'DataCite abstract is missing').toBeTruthy();
      expect(dataciteOther, 'DataCite Other description is missing').toBeTruthy();

      const abstractText = descriptionBody(dataciteAbstract);
      for (const [section, value] of entered) {
        if (GEM_ABSTRACT_SECTIONS.has(section)) {
          expect(abstractText, `DataCite abstract should keep ${section}`).toContain(value);
        }
      }
      expect(descriptionBody(dataciteOther)).toBe(entered.get('Other'));

      const icgemDescriptions = asArray(
        envelope['grav:globalGravityProduct']?.['grav:descriptions']?.['grav:description'],
      );
      for (const [section, value] of entered) {
        const match = icgemDescriptions.find((node) => node.section === section);
        expect(match, `ICGEM description ${section} is missing`).toBeTruthy();
        expect(descriptionBody(match)).toBe(value);
      }
      return;
    }

    for (const [type, value] of entered) {
      const match = dataciteDescriptions.find((node) => node.descriptionType === type);
      expect(match, `DataCite description ${type} is missing`).toBeTruthy();
      expect(descriptionBody(match)).toBe(value);
    }
  });
});
