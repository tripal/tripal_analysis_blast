
# Configuring Display of BLAST Results

## Adding the Blast Results field to your content types

The Blast Results field will be automatically added to existing sequence content types when this module is installed,
however if you later add new content types, or if you import content type collections after this module is installed,
you may need to add the field to your new content types.

!!! hint
    Make sure you have imported the genomic content type collection, this contains the
    "Gene" and "mRNA" content types.
    **Tripal → Page Structure → + Import type collection**

Follow the following steps to easily add the Blast Results field to new content types:

1. Navigate to **Tripal → Extensions → Tripal Analysis Blast**

2. Click on **Tripal Analysis Blast: Field Installation**

3. Click the **Install Fields** button. here is an example of what you might see:
   ![Screen appearance after fields were installed](config_fields_installed.png)

## Database Configuration

### Adding a New Database

A chado database record is just a reference to an internal or external web site.
It consists of the database name, an optional description, and optional URL information.

To view or add databases, navigate to
**Tripal → Tripal Terms → Manage External Databases**

Click "+ Add a new database"

Enter a name and description as appropriate.
The important field to include is the **Database URL Prefix**.
This is what will allow you to make blast hits on your pages clickable and link directly
to the external database.

!!! note
    When this module is installed, records are created for several important databases:
    NCBI GenBank, UniProtKB/Swiss-Prot, and UniProtKB/TrEMBL.

### Configuring Existing Databases

**Tripal → Extensions → Tripal Analysis Blast → Tripal Analysis Blast: Configuration**

!!! warning "Under Development"

    This documentation is still being developed as this module is being upgraded.


## Display Configuration

You can configure how many blast results are displayed at one time by changing a value
in the field formatter settings.

1. Navigate to **Tripal → Page Structure**

2. For the content type of interest, e.g. "Gene" or "mRNA", on the right select "Manage display" from the pull-down.

3. Click the "Default" tab.

4. Click the gear icon at the far right on the "Blast Results" field. You will see the following option:
   ![Blast Results formatter settings](config_formatter_1.png)

5. Modify the displayed value, then click "Update".

6. You also have to click the "Save" button to save these changes.
