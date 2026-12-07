
# Step-by-step Tutorial

We will go through all the steps of adding blast results to a Tripal site.

1. Install the Tripal Analysis Blast module
    1. TBD

2. Enable the Tripal Analysis Blast module
    1. Command line: `drush en tripal_analysis_blast`
    2. Or through the user interface: **Extend → Check: Tripal Analysis Blast → Click the Install button**

3. Rebuild the Drupal cache
    1. Command line: `drush cache:rebuild`
    2. Or through the user interface: **Configuration → Development → Performance → Clear all caches**

4. Prepare the content types we will need.
    1. Navigate to **Tripal → Page Structure → + Import type collection**
    2. Check **Genomic Content Types (Chado)**
    3. Click the **Import** button.
    4. Run the job with the command provided, e.g. `drush trp-run-jobs --job_id=3 --username=drupaladmin --root=/var/www/drupal/web`

5. Add the blast results field.
    1. Navigate to  **Tripal → Extensions → Tripal Analysis Blast**
    2. Click on **Tripal Analysis Blast: Field Installation**
    3. Click the **Install Fields** button.

6. We will need an organism record as described in the [Tripal Tutorial: Create an Organism Page](https://tripaldoc.readthedocs.io/en/latest/site_building/example_genomic/organisms.html). Here we will just add the required fields
    1. Navigate to  **Tripal → Content → + Add Tripal Content**
    2. Select **Organism**
    3. For genus and species enter **Citrus** and **sinensis**
    4. Click on **Save**

7. We will need an analysis record as described in the [Tripal Tutorial: Create a Genome Assembly Page](https://tripaldoc.readthedocs.io/en/latest/site_building/example_genomic/analyses.html). Here we will just add the required fields
    1. Navigate to  **Tripal → Content → + Add Tripal Content**
    2. Click on **Genome Assembly** (you could also select **Genome Annotation** or a plain **Analysis** if appropriate)
    3. Enter these fields

        | Field | Value |
        |-------|-------|
        | Name  | Whole Genome Assembly and Annotation of Citrus sinensis (JGI) |
        | Program, Pipeline, Workflow or Method Name | Assembly and Annotation Performed by JGI |
        | Program Version | Phytozome v9 |
        | Data Source Name | Phytozome |

    4. Click on **Save**

8. We will load the mRNA FASTA file from the [Tripal tutorial](https://tripaldoc.readthedocs.io/en/latest/site_building/example_genomic/genomes_and_genes.html):
    1. Download this file [Citrus_sinensis-orange1.1g015632m.g.fasta](Citrus_sinensis-orange1.1g015632m.g.fasta) to your computer
    2. Navigate to  **Tripal → Data Loaders → Chado FASTA File Loader**
    3. Click **Browse** and select the location where you saved this file
    4. Click the **Upload File** button
    5. For **Analysis**, select **Whole Genome Assembly and Annotation of Citrus sinensis (JGI)**
    6. For **Organism**, select **Citrus sinensis**
    7. For **Sequence Type**, type in **mRNA**. The autocomplete will provide the option **mRNA (SO:0000234)**. Click on that
    8. The remainder is left at defaults. Click the **Import FASTA file** button
    9. Run the job using the command provided, e.g. `drush trp-run-jobs --job_id=4 --username=drupaladmin --root=/var/www/drupal/web`

        ```
        2026-12-31 23:59:59
        Tripal Job Launcher
        Running as user 'drupaladmin'
        -------------------
        2026-12-31 23:59:59: Job ID 4.
        2026-12-31 23:59:59: Calling: tripal_run_importer(6)
        Running 'Chado FASTA File Loader' importer
        NOTE: Loading of this file is performed using a database transaction. If it fails
        or is terminated prematurely then all insertions and updates are rolled back and
        will not be found in the database
        Step 1: Finding sequences...
        Step 2: Importing sequences...
        Found 9 sequence(s).
        Percent complete: 0.00 %. Memory: 38,682,432 bytes.
        Percent complete: 100.00 %. Memory: 38,946,312 bytes.
        Done.
        ```

9. Create the SwissProt blast database
    1. Create an appropriate directory on your computer and change to that directory
    2. Download SwissProt:
       `wget ftp://ftp.uniprot.org/pub/databases/uniprot/current_release/knowledgebase/complete/uniprot_sprot.fasta.gz`
    3. Compile the BLAST database:
       `zcat uniprot_sprot.fasta.gz | makeblastdb -in - -dbtype prot -title SwissProt -out uniprot_sprot` 

10. Run the BLAST search on the mRNA sequences that you downloaded in step 8 to generate an xml file
    1. `blastx -query Citrus_sinensis-orange1.1g015632m.g.fasta -db uniprot_sprot -outfmt 5 -out Citrus_sinensis-orange1.1g015632m.g.xml`

11. Create an analysis for this blast search
    1. Navigate to  **Tripal → Content → + Add Tripal Content**
    2. Select **BLAST Results**
    3. Enter these fields

        | Field | Value |
        |-------|-------|
        | Name  | BLAST search of Citrus sinensis mRNA predictions to UniProtKB/Swiss-Prot release 2026_04 |
        | Description | Results from this BLAST analysis are presented on mRNA pages linked to the Citrus sinensus genome assembly |
        | Program, Pipeline, Workflow or Method Name | NCBI blastx+ |
        | Program Version | 2.17.0+ |
        | Data Source Name | Phytozome |
        | Relationship | part_of (SO:part_of) and Whole Genome Assembly and Annotation of Citrus sinensis (JGI) |

    4. Click on **Save**
    5. Note that the relationship provides the link back to the genome assembly analysis

12. Import the xml file
    1. If necessary, move the xml file to a location you can access for uploading 
    2. Navigate to  **Tripal → Data Loaders → Chado FASTA File Loader**
    3. Select **Chado BLAST xml results loader**
    4. Upload the XML file
    5. For **Analysis**, select **BLAST search of Citrus sinensis mRNA predictions to UniProtKB/Swiss-Prot release 2026_04**
    6. For **Database**, select **UniProtKB/Swiss-Prot**
    7. Remainder can be left at defaults
    8. Click the **Import Blast XML file" button
    9. Run the job using the command provided

        ```
        2026-12-31 23:59:59
        Tripal Job Launcher
        Running as user 'drupaladmin'
        -------------------
        2026-12-31 23:59:59: Job ID 5.
        2026-12-31 23:59:59: Calling: tripal_run_importer(8)
        Running 'Chado BLAST XML results loader' importer
        NOTE: Loading of this file is performed using a database transaction. If it fails or is terminated prematurely then all insertions and updates are rolled back and will not be found in the database
        T_blastXML_load: Parsing file "/tmp/tripal_analysis_blast_temp_1902_0.xml" from "/tmp/Citrus_sinensis-orange1.1g015632m.g.xml"
        Percent complete: 11.11 %. Memory: 39,070,080 bytes.
        Percent complete: 100.00 %. Memory: 39,070,192 bytes.
        T_blastXML_summary: Processed 1 XML file.
        T_blastXML_summary: The file contained 9 query sequences.
        T_blastXML_summary: Stored 225 individual blast hits.
        Done.
        ```

13. Publish the mRNA pages
    1. Navigate to **Tripal → Content → + Publish Tripal Content**
    2. For **Content type** select **mRNA**
    3. Click the **Publish** button
    4. (If the content was previously published you would also want to select **Republish**)
    5. Run the job using the command provided
