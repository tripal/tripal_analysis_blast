
# Configuring BLAST

Adding the Blast Results field to your content types
----------------------------------------------------

The Blast Results field will be automatically added to existing sequence content types when this module is installed,
however if you later add new content types, or if you import content type collections after this module is installed,
you man need to add the field to your new content types.

Follow the following steps to easily add the Blast Results field to new content types:

1. Navigate to **Tripal → Extensions → Tripal Analysis Blast**

2. Click on **Tripal Analysis Blast: Field Installation**

3. And click the **Install Fields** button.

Database Configuration
----------------------

!!! warning "Under Development"

    This documentation is still being developed as this module is being upgraded.


Display Configuration
---------------------

You can configure how many blast results are displayed at one time, by changing the value
in the field formatter settings.

1. Navigate to **Tripal → Page Structure**

2. For the content type of interest, e.g. "Gene" or "mRNA", on the right select "Manage display" from the pull-down.

3. Click the "Default" tab.

4. Click the gear icon at the far right on the "Blast Results" field. You will see the following option:
   ![Blast Results formatter settings](config_formatter_1.png)

5. Modify the displayed value, then click "Update".

6. You also have to click the "Save" button to save these changes.

