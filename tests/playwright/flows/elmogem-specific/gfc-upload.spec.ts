import fs from 'fs';
import path from 'path';
import { test, expect } from '@playwright/test';
import { navigateToHome, openLanguageMenu } from '../../utils';
import { getTranslations } from '../../utils/translations';

const GFC_EXAMPLES_DIR = path.join(__dirname, 'gfc-files-examples');
const OUTPUT_DATA_REFERENCE_DIR = path.join(__dirname, '../outputDataReference');

const WGS72_GFC = path.join(GFC_EXAMPLES_DIR, 'WGS72.gfc');
const EHFM_GFC = path.join(GFC_EXAMPLES_DIR, 'EHFM_Earth_7200.gfc');
const DV_ELL_GFC = path.join(GFC_EXAMPLES_DIR, 'dV_ELL_Earth2014_5480_plusGRS80.gfc');
const MINIMAL_XML = path.join(OUTPUT_DATA_REFERENCE_DIR, 'minimal.xml');
const MINIMAL_JSON = path.join(OUTPUT_DATA_REFERENCE_DIR, 'minimal.json');

const enGfcUpload = (getTranslations('en') as { modals: { gfcUpload: Record<string, string> } }).modals.gfcUpload;
const deGfcUpload = (getTranslations('de') as { modals: { gfcUpload: Record<string, string> } }).modals.gfcUpload;


async function openGfcUploadModal(page: import('@playwright/test').Page) {
  await page.locator('#button-ggms-gfc-upload').click();
  await expect(page.locator('#modal-ggms-gfc-upload')).toBeVisible();
}

async function setGfcInputFile(page: import('@playwright/test').Page, filePath: string) {
  const fileInput = page.locator('#input-ggms-gfc-file');
  await fileInput.setInputFiles(filePath);
  await fileInput.dispatchEvent('change');
}

async function fillMetadataFromGfc(page: import('@playwright/test').Page) {
  await page.locator('#button-ggms-gfc-fill-metadata').click();
  await expect(page.locator('#modal-ggms-gfc-upload')).toBeHidden();
}

async function relatedWorks(page: import('@playwright/test').Page) {
  const raw = await page.locator('input[name="relatedWorksPayload"]').inputValue();
  return JSON.parse(raw) as Array<{
    identifier: string;
    identifierType: string;
    relation: string;
    relationId: string;
  }>;
}

function expectBlankRelations(works: Array<{ identifier: string; identifierType: string; relation: string; relationId: string }>) {
  for (const work of works) {
    expect(work.relation).toBe('');
    expect(work.relationId).toBe('');
    expect(work.identifierType).toBe(/^https?:\/\//i.test(work.identifier) ? 'URL' : 'DOI');
  }
}

async function selectFileNamed(
  page: import('@playwright/test').Page,
  filePath: string,
  fileName: string,
  mimeType = 'application/octet-stream',
) {
  const fileBytes = Array.from(fs.readFileSync(filePath));

  await page.evaluate(
    ({ name, type, bytes }) => {
      const input = document.querySelector('#input-ggms-gfc-file');
      if (!(input instanceof HTMLInputElement)) {
        throw new Error('GFC file input not found');
      }
      const file = new File([new Uint8Array(bytes)], name, { type });
      const dataTransfer = new DataTransfer();
      dataTransfer.items.add(file);
      input.files = dataTransfer.files;
      input.dispatchEvent(new Event('change', { bubbles: true }));
    },
    { name: fileName, type: mimeType, bytes: fileBytes },
  );
}

async function dropFileOnGfcZone(
  page: import('@playwright/test').Page,
  filePath: string,
  fileName: string,
  mimeType: string,
) {
  const fileBytes = Array.from(fs.readFileSync(filePath));

  await page.evaluate(
    ({ selector, name, type, bytes }) => {
      const dropZone = document.querySelector(selector);
      if (!dropZone) {
        throw new Error(`Drop zone not found: ${selector}`);
      }
      const file = new File([new Uint8Array(bytes)], name, { type });
      const dataTransfer = new DataTransfer();
      dataTransfer.items.add(file);
      const dropEvent = new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer });
      dropZone.dispatchEvent(dropEvent);
    },
    {
      selector: '#panel-ggms-gfc-dropfile',
      name: fileName,
      type: mimeType,
      bytes: fileBytes,
    },
  );
}

test.describe('GFC model file upload – GGMs Properties', () => {
  test.beforeEach(async ({ page }) => {
    await navigateToHome(page);
    await expect(page.locator('#button-ggms-gfc-upload')).toBeVisible();
  });

  test('shows upload button and opens modal with file drop zone and text field', async ({ page }) => {
    await expect(page.locator('#button-ggms-gfc-upload')).toHaveText(enGfcUpload.uploadButton);

    await openGfcUploadModal(page);

    await expect(page.locator('#input-ggms-gfc-file')).toBeAttached();
    await expect(page.locator('#panel-ggms-gfc-dropfile')).toBeVisible();
    await expect(page.locator('#panel-ggms-gfc-dropfile')).toContainText(enGfcUpload.dropZone);
    await expect(page.locator('#panel-ggms-gfc-dropfile')).toContainText(enGfcUpload.selectFile);
    await expect(page.locator('#textarea-ggms-gfc-header-text')).toBeVisible();
    await expect(page.locator('#button-ggms-gfc-fill-metadata')).toHaveText(enGfcUpload.fillMetadata);
    await expect(page.locator('#modal-ggms-gfc-upload')).not.toContainText('Durchsuchen');
  });

  test('shows German modal text when editor language is German', async ({ page }) => {
    const languageMenu = await openLanguageMenu(page);
    await languageMenu.locator('[data-bs-language-value="de"]').click();

    await openGfcUploadModal(page);

    await expect(page.locator('#modal-ggms-gfc-upload-label')).toHaveText(deGfcUpload.modalTitle);
    await expect(page.locator('#panel-ggms-gfc-dropfile')).toContainText(deGfcUpload.dropZone);
    await expect(page.locator('#panel-ggms-gfc-dropfile')).toContainText(deGfcUpload.selectFile);
    await expect(page.locator('#button-ggms-gfc-fill-metadata')).toHaveText(deGfcUpload.fillMetadata);
    await expect(page.locator('#modal-ggms-gfc-upload')).not.toContainText('Durchsuchen');
  });

  test('populates fields from WGS72.gfc file upload', async ({ page }) => {
    await openGfcUploadModal(page);
    await setGfcInputFile(page, WGS72_GFC);
    await fillMetadataFromGfc(page);

    await expect(page.locator('#input-model-name')).toHaveValue('WGS72');
    await expect(page.locator('#input-degree')).toHaveValue('28');
    await expect(page.locator('#input-errors')).toHaveValue('no');
    await expect(page.locator('#input-radius')).toHaveValue('0.6378135E+07');
    await expect(page.locator('#input-earth-gravity-constant')).toHaveValue('0.3986005E+15');
    expect(await relatedWorks(page)).toEqual([]);
  });

  test('populates fields from EHFM_Earth_7200.gfc file upload', async ({ page }) => {
    await openGfcUploadModal(page);
    await setGfcInputFile(page, EHFM_GFC);
    await fillMetadataFromGfc(page);

    await expect(page.locator('#input-model-name')).toHaveValue('EHFM_Earth_7200');
    await expect(page.locator('#input-degree')).toHaveValue('7300');
    await expect(page.locator('#input-errors')).toHaveValue('no');
    await expect(page.locator('#input-radius')).toHaveValue('6.378137000E+06');
    await expect(page.locator('#input-earth-gravity-constant')).toHaveValue('3.986004418E+14');

    const works = await relatedWorks(page);
    expect(works.map((work) => work.identifier)).toEqual([
      '10.5880/icgem.2024.002',
      'http://creativecommons.org/licenses/by/4.0/',
      '10.1016/j.jag.2015.03.001',
      '10.1007/s10712-016-9382-2',
      '10.1007/s00190-013-0654-z',
    ]);
    expectBlankRelations(works);
  });

  test('populates fields from dV_ELL_Earth2014_5480_plusGRS80.gfc including tide system', async ({ page }) => {
    await openGfcUploadModal(page);
    await setGfcInputFile(page, DV_ELL_GFC);
    await fillMetadataFromGfc(page);

    await expect(page.locator('#input-model-name')).toHaveValue('dV_ELL_Earth2014_5480_plusGRS80');
    await expect(page.locator('#input-degree')).toHaveValue('5480');
    await expect(page.locator('#input-tide-system')).toHaveValue('Tide-free');
    await expect(page.locator('#input-radius')).toHaveValue('0.63781370000D+07');
    await expect(page.locator('#input-earth-gravity-constant')).toHaveValue('0.39860050000D+15');
    await expect(page.locator('#input-errors')).toHaveValue('');

    const works = await relatedWorks(page);
    expect(works.map((work) => work.identifier)).toEqual([
      'http://ddfe.curtin.edu.au/gravitymodels/Earth2014/potential_model/',
      'http://mediatum.ub.tum.de?id=1349781',
      '10.1007/s10712-016-9382-2',
      '10.1016/j.jag.2015.03.001',
      '10.1002/2013JB010457',
    ]);
    expectBlankRelations(works);
  });

  test('free text field overwrites values parsed from file', async ({ page }) => {
    await openGfcUploadModal(page);
    await setGfcInputFile(page, WGS72_GFC);
    await page.locator('#textarea-ggms-gfc-header-text').fill(
      'max_degree 99\nerrors formal\nearth_gravity_constant 1.0E+14'
    );
    await fillMetadataFromGfc(page);

    await expect(page.locator('#input-model-name')).toHaveValue('WGS72');
    await expect(page.locator('#input-degree')).toHaveValue('99');
    await expect(page.locator('#input-errors')).toHaveValue('formal');
    await expect(page.locator('#input-earth-gravity-constant')).toHaveValue('1.0E+14');
    await expect(page.locator('#input-radius')).toHaveValue('0.6378135E+07');
    expect(await relatedWorks(page)).toEqual([]);
  });

  test('populates fields from pasted header text only', async ({ page }) => {
    await openGfcUploadModal(page);
    await page.locator('#textarea-ggms-gfc-header-text').fill(
      'modelname TestModel\nmax_degree 7200\ntide_system tide-free\nerrors no\nradius 6.378137000E+06\nearth_gravity_constant 3.986004418E+14'
    );
    await fillMetadataFromGfc(page);

    await expect(page.locator('#input-model-name')).toHaveValue('TestModel');
    await expect(page.locator('#input-degree')).toHaveValue('7200');
    await expect(page.locator('#input-tide-system')).toHaveValue('Tide-free');
    await expect(page.locator('#input-errors')).toHaveValue('no');
    await expect(page.locator('#input-radius')).toHaveValue('6.378137000E+06');
    await expect(page.locator('#input-earth-gravity-constant')).toHaveValue('3.986004418E+14');
    expect(await relatedWorks(page)).toEqual([]);
  });

  test('shows error when neither file nor text is provided', async ({ page }) => {
    await openGfcUploadModal(page);
    await page.locator('#button-ggms-gfc-fill-metadata').click();

    await expect(page.locator('#modal-ggms-gfc-upload')).toBeVisible();
    await expect(page.locator('#ggms-gfc-upload-status')).toBeVisible();
    await expect(page.locator('#ggms-gfc-upload-status')).toContainText(enGfcUpload.errorNoInput);
  });

  test.describe('files of any name', () => {
    test('populates fields from a file with no extension', async ({ page }) => {
      await openGfcUploadModal(page);
      await selectFileNamed(page, WGS72_GFC, 'WGS72');
      await expect(page.locator('#ggms-gfc-selected-filename')).toHaveText('WGS72');
      await expect(page.locator('#ggms-gfc-upload-status')).toBeHidden();
      await fillMetadataFromGfc(page);

      await expect(page.locator('#input-model-name')).toHaveValue('WGS72');
      await expect(page.locator('#input-degree')).toHaveValue('28');
      await expect(page.locator('#input-errors')).toHaveValue('no');
      await expect(page.locator('#input-radius')).toHaveValue('0.6378135E+07');
      await expect(page.locator('#input-earth-gravity-constant')).toHaveValue('0.3986005E+15');
    });

    test('populates fields from a .txt file', async ({ page }) => {
      await openGfcUploadModal(page);
      await selectFileNamed(page, WGS72_GFC, 'WGS72.txt', 'text/plain');
      await expect(page.locator('#ggms-gfc-selected-filename')).toHaveText('WGS72.txt');
      await fillMetadataFromGfc(page);

      await expect(page.locator('#input-degree')).toHaveValue('28');
      await expect(page.locator('#input-radius')).toHaveValue('0.6378135E+07');
    });

    test('accepts an XML file and fills metadata', async ({ page }) => {
      await openGfcUploadModal(page);
      await setGfcInputFile(page, MINIMAL_XML);
      await expect(page.locator('#ggms-gfc-selected-filename')).toHaveText('minimal.xml');
      await expect(page.locator('#ggms-gfc-upload-status')).toBeHidden();
      await fillMetadataFromGfc(page);
    });

    test('does not add the same citation twice', async ({ page }) => {
      await openGfcUploadModal(page);
      await setGfcInputFile(page, EHFM_GFC);
      await fillMetadataFromGfc(page);

      const first = await relatedWorks(page);
      expect(first).toHaveLength(5);

      await openGfcUploadModal(page);
      await setGfcInputFile(page, EHFM_GFC);
      await fillMetadataFromGfc(page);

      expect(await relatedWorks(page)).toEqual(first);
    });

    test('accepts a JSON file selected from the file input', async ({ page }) => {
      await openGfcUploadModal(page);
      await setGfcInputFile(page, MINIMAL_JSON);
      await expect(page.locator('#ggms-gfc-selected-filename')).toHaveText('minimal.json');
      await expect(page.locator('#ggms-gfc-upload-status')).toBeHidden();
    });

    test('accepts an XML file dropped on the drop zone', async ({ page }) => {
      await openGfcUploadModal(page);
      await dropFileOnGfcZone(page, MINIMAL_XML, 'minimal.xml', 'application/xml');
      await expect(page.locator('#ggms-gfc-selected-filename')).toHaveText('minimal.xml');
      await expect(page.locator('#ggms-gfc-upload-status')).toBeHidden();
    });

    test('accepts a JSON file dropped on the drop zone', async ({ page }) => {
      await openGfcUploadModal(page);
      await dropFileOnGfcZone(page, MINIMAL_JSON, 'dropped.json', 'application/json');
      await expect(page.locator('#ggms-gfc-selected-filename')).toHaveText('dropped.json');
      await expect(page.locator('#ggms-gfc-upload-status')).toBeHidden();
    });
  });
});
